<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\FilenameSanitizerBundle\Test\Util;

use Contao\Config;
use HeimrichHannot\FilenameSanitizerBundle\DataContainer\SettingsContainer;
use HeimrichHannot\FilenameSanitizerBundle\Util\FilenameSanitizerUtil;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;

class FilenameSanitizerUtilTest extends TestCase
{
    private FilenameSanitizerUtil $util;

    protected function setUp(): void
    {
        parent::setUp();

        $this->util = new FilenameSanitizerUtil(new EventDispatcher(), new RequestStack(), '/tmp');

        foreach (SettingsContainer::DEFAULTS as $field => $value) {
            Config::set($field, \is_array($value) ? serialize($value) : $value);
        }
    }

    public function testAlphabets(): void
    {
        Config::set('fs_condenseSeparators', false);
        Config::set('fs_trim', false);
        Config::set('fs_replaceChar', '');

        Config::set('fs_validAlphabets', serialize([SettingsContainer::CAPITAL_LETTERS]));
        $this->assertSame('TESTTESTTEST', $this->util->sanitizeString('Test test-1234_tesT'));

        Config::set('fs_validAlphabets', serialize([SettingsContainer::SMALL_LETTERS]));
        $this->assertSame('testtesttest', $this->util->sanitizeString('Test test-1234_tesT'));

        Config::set('fs_validAlphabets', serialize([SettingsContainer::NUMBERS]));
        $this->assertSame('1234', $this->util->sanitizeString('Test test-1234_tesT'));

        Config::set('fs_validAlphabets', serialize([SettingsContainer::SPECIAL_CHARS]));
        Config::set('fs_validSpecialChars', '-_');
        $this->assertSame('-_', $this->util->sanitizeString('Test test-1234_tesT'));

        Config::set('fs_validSpecialChars', '- _/');
        $this->assertSame(' -_/', $this->util->sanitizeString('Test test-1234_tesT/'));
    }

    public function testReplaceCharAndCondense(): void
    {
        Config::set('fs_trim', false);
        Config::set('fs_condenseSeparators', false);
        Config::set('fs_replaceChar', '@');
        $this->assertSame('test@test@1234@test', $this->util->sanitizeString('Test test-1234_tesT'));

        Config::set('fs_replaceChar', '-');
        $this->assertSame('test--test--1234-test', $this->util->sanitizeString('Test  test-@1234_tesT'));

        Config::set('fs_condenseSeparators', true);
        $this->assertSame('test-test-1234-test', $this->util->sanitizeString('Test  test-@1234_tesT'));
    }

    public function testDefaults(): void
    {
        $this->assertSame('test-test-1234-test', $this->util->sanitizeString('Test  test--1234_tesT'));
        $this->assertSame('test', $this->util->sanitizeString('  test   '));
        $this->assertSame('aerger-ueber-groesse-strasse', $this->util->sanitizeString('Ärger über Größe Straße'));
        // only the replacements above are transliterated, other letters go
        $this->assertSame('foto-2026-12-11-caf', $this->util->sanitizeString('Foto 2026_12_11 (Café)'));
        // macOS uploads come decomposed (NFD)
        $this->assertSame('muenchen', $this->util->sanitizeString("Mu\u{0308}nchen"));
    }
}
