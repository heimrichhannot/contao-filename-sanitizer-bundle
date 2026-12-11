<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\FilenameSanitizerBundle\Command;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\File;
use Contao\FilesModel;
use Contao\Folder;
use Contao\Model\Collection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use HeimrichHannot\FilenameSanitizerBundle\Util\FilenameSanitizerUtil;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'huh_filename_sanitizer:sanitize',
    description: 'Sanitizes filenames in a Contao CMS instance. Please use it with caution!',
)]
class SanitizeCommand extends Command
{
    use LockableTrait;

    protected SymfonyStyle $io;
    protected array $ids = [];
    protected array $paths = [];
    protected ?string $domain = null;
    protected bool $dryRun = false;
    protected bool $recursive = false;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly FilenameSanitizerUtil $util,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    public function findMultipleFoldersByFolder(string $strPath, array $arrOptions = []): ?Collection
    {
        $t = 'tl_files';
        $strPath = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $strPath);

        return FilesModel::findBy(["$t.type='folder' AND $t.path LIKE ? AND $t.path NOT LIKE ?"], [$strPath.'/%', $strPath.'/%/%'], $arrOptions);
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'See what the command would do');

        $this->addOption('ids', null, InputOption::VALUE_OPTIONAL,
            'Pass in one or a *pipe* separated list of IDs (tl_files.id); example: 1|2|3');

        $this->addOption('paths', null, InputOption::VALUE_OPTIONAL,
            'Pass in one or a *pipe* separated list of paths (relative to the Contao root directory); example: files|files/some-folder|files/Hello, John');

        $this->addOption('recursive', 'R', InputOption::VALUE_NONE, 'Also process files/folders inside folders');

        $this->addOption('domain', null, InputOption::VALUE_OPTIONAL,
            'The domain for the htaccess rewrite rules');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $this->io->error('The command is already running in another process.');

            return Command::FAILURE;
        }

        try {
            return $this->sanitizeFiles($input);
        } finally {
            $this->release();
        }
    }

    protected function sanitizeFiles(InputInterface $input): int
    {
        $this->framework->initialize();

        $this->dryRun = (bool) $input->getOption('dry-run');
        $this->recursive = (bool) $input->getOption('recursive');

        $this->domain = $input->getOption('domain');

        if ($input->getOption('ids')) {
            $this->ids = explode('|', $input->getOption('ids'));
        } else {
            $this->ids = [];
        }

        if ($input->getOption('paths')) {
            $this->paths = explode('|', $input->getOption('paths'));

            // remove trailing slashes
            $this->paths = array_map(static fn (string $path): string => rtrim($path, '/'), $this->paths);
        } else {
            $this->paths = [];
        }

        $this->io->warning('Welcome to the filename sanitizer command. Please use it with caution and only if you know what you\'re doing!');

        if (empty($this->ids) && empty($this->paths)) {
            $this->io->error('You have to either pass in ids or paths in order to proceed.');

            return Command::SUCCESS;
        }

        // avoid sql injection
        if (!empty($this->ids)) {
            $this->ids = array_map('intval', $this->ids);
        }

        // retrieve the files/folders
        $records = $this->retrieveFiles($this->ids, $this->paths);

        // filter out files already sane or producing some kind of issue
        [$hints, $records] = $this->cleanupFiles($records);

        $tableRows = [];

        foreach ($records as $path => $record) {
            $tableRows[] = [
                $path,
                $record['sanitizedFilename'],
            ];
        }

        $this->io->table(
            ['Current name', 'Name after sanitizing'],
            $tableRows
        );

        if (!empty($hints)) {
            $this->io->warning('The following files/folders will not be processed:');

            $this->io->writeln($hints);
        }

        if (empty($records)) {
            $this->io->success('No file or folder names need to be sanitized.');

            return Command::SUCCESS;
        }

        $answer = $this->io->confirm(sprintf('The %s files/folders above will be renamed. Do you want to proceed?', \count($records)), false);

        if (!$answer) {
            return Command::SUCCESS;
        }

        $answer = $this->io->confirm('Did you create a backup of the database table "tl_files" and your "files" folder for the worst case?', false);

        if (!$answer) {
            $this->io->error('Please create a backup of tl_files and your files folder first!');

            return Command::SUCCESS;
        }

        $this->sanitize($records);

        $this->outputHtaccessRewriteRules($records);

        $this->io->success('Sanitizing finished.');

        return Command::SUCCESS;
    }

    protected function sanitize(array $records): void
    {
        foreach ($records as $path => $record) {
            $data = $record['data'];

            $this->io->write('Renaming "'.$path.'"... ');

            // get path from FilesModel -> might have changed because of folder rename
            $fileModel = FilesModel::findById($data['id']);

            if (null === $fileModel) {
                continue;
            }

            if ('folder' === $data['type']) {
                if (!$this->dryRun) {
                    $folder = new Folder($fileModel->path);

                    $this->util->sanitizeFolder($folder);
                }
            } elseif ('file' === $data['type']) {
                if (!$this->dryRun) {
                    $file = new File($fileModel->path);

                    $this->util->sanitizeFile($file);
                }
            }

            $this->io->write('Success');
            $this->io->newLine();
        }
    }

    protected function outputHtaccessRewriteRules(array $records): void
    {
        $basePrinted = false;

        foreach ($records as $path => $record) {
            $newFile = FilesModel::findById($record['data']['id']);

            if (null !== $newFile && ($this->dryRun || $newFile->path !== $path) && $newFile->path) {
                if (!$basePrinted) {
                    $basePrinted = true;

                    $this->io->note('htaccess rewrite rules');
                    $this->io->writeln('RewriteEngine on');
                }

                $this->io->writeln('RewriteCond %{REQUEST_URI} "^/'.preg_quote($path).'$"');
                $this->io->writeln(sprintf('RewriteRule .* "%s/%s" [R=301,L]', $this->domain, $newFile->path));
            }
        }
    }

    protected function retrieveFiles(array $ids, array $paths): array
    {
        $result = [];

        if (!empty($ids)) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT * FROM tl_files WHERE id IN (?)',
                [$ids],
                [ArrayParameterType::INTEGER],
            );

            foreach ($rows as $row) {
                $result[$row['path']] = $row;
                $result = $this->retrieveChildren($row, $result);
            }
        }

        if (!empty($paths)) {
            // special case "files"
            $records = \in_array('files', $paths, true) ? FilesModel::findAll() : FilesModel::findMultipleByPaths($paths);

            foreach ($records ?? [] as $record) {
                $row = $record->row();
                $result[$row['path']] = $row;
                $result = $this->retrieveChildren($row, $result);
            }
        }

        ksort($result);

        return $result;
    }

    protected function retrieveChildren(array $record, array $result): array
    {
        if (!$this->recursive || 'folder' !== $record['type']) {
            return $result;
        }

        // get direct children of the folder (non-recursive)
        $fileChildren = FilesModel::findMultipleFilesByFolder($record['path']);

        if ($fileChildren instanceof Collection) {
            $result = array_merge($result, $this->retrieveFiles([], $fileChildren->fetchEach('path')));
        }

        $folderChildren = $this->findMultipleFoldersByFolder($record['path']);

        if ($folderChildren instanceof Collection) {
            $result = array_merge($result, $this->retrieveFiles([], $folderChildren->fetchEach('path')));
        }

        return $result;
    }

    protected function cleanupFiles(array $records): array
    {
        $result = [];
        $hints = [];
        $targetPaths = [];

        foreach ($records as $path => $record) {
            $pathInfo = pathinfo($record['path']);

            $filename = $pathInfo['filename'];

            $sanitizedFilename = $this->util->sanitizeString($filename);

            $sanitized = 'folder' === $record['type'] ? $sanitizedFilename : $sanitizedFilename.(!empty($pathInfo['extension']) ? '.'.strtolower($pathInfo['extension']) : '');

            // remove files not existing
            if (!file_exists($this->projectDir.'/'.$path)) {
                $hints[] = 'Skipping "'.$path.'" since the file/folder does not exist in the file system.';

                continue;
            }

            // remove files already sane
            if ($sanitizedFilename === $filename) {
                $hints[] = 'Skipping "'.$path.'" since the filename is already sane.';

                continue;
            }

            // remove files where the sanitized version already exists in order to prevent data loss
            if (file_exists($this->projectDir.'/'.$pathInfo['dirname'].'/'.$sanitized)) {
                $hints[] = 'Skipping "'.$path.'" since a file/folder with the sanitized filename "'.$sanitized.'" already exists in the file system.';

                continue;
            }

            // remove doubled file/folder names AFTER sanitizing
            if (!\in_array($pathInfo['dirname'].'/'.$sanitized, $targetPaths)) {
                $targetPaths[] = $pathInfo['dirname'].'/'.$sanitized;
            } else {
                $hints[] = 'Skipping "'.$path.'" since a file/folder whose name would become the same like this one after sanitizing.';

                continue;
            }

            $result[$path] = [
                'data' => $record,
                'sanitizedFilename' => $sanitized,
            ];
        }

        return [$hints, $result];
    }
}
