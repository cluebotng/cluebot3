<?php

/*
 * Copyright (C) 2026 Jacobi Carter
 *
 * This file is part of ClueBot III.
 *
 * ClueBot III is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * ClueBot III is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with ClueBot III.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace ClueBot3\Tests;

use PHPUnit\Framework\TestCase;

use function ClueBot3\doarchive;
use function ClueBot3\splitintosections;

final class DoArchiveTest extends TestCase
{
    private const PAGE = 'Talk:Example';
    private const HEADER = "{{Talk header}}\n";

    private array $savedGlobals = [];
    private object $wpapi;

    protected function setUp(): void
    {
        foreach (['logger', 'wpapi', 'wpq'] as $name) {
            $this->savedGlobals[$name] = $GLOBALS[$name] ?? null;
        }

        // doarchive calls isHandling, which the PSR NullLogger does not provide
        $GLOBALS['logger'] = new \Monolog\Logger('test');

        // Fake of \Wikipedia\Api, backed by in-memory revisions & pages
        $this->wpapi = new class {
            // Revisions of PAGE, newest first: [revid, timestamp, content]
            public array $revisions = [];
            // Current content of any other page (archives)
            public array $pages = [];
            // Every edit made: [page, data, summary]
            public array $edits = [];

            public function revisions($page, $count = 1, $dir = 'older', $content = false, $revid = null)
            {
                $start = 0;
                if ($revid !== null) {
                    $start = array_search($revid, array_column($this->revisions, 'revid'));
                }

                $ret = [];
                foreach (array_slice($this->revisions, $start, $count) as $rev) {
                    $data = ['revid' => $rev['revid'], 'timestamp' => $rev['timestamp']];
                    if ($content) {
                        $data['slots'] = ['main' => ['*' => $rev['content']]];
                    }
                    $ret[] = $data;
                }
                return $ret;
            }

            public function edit($page, $data, $summary = '', $minor = false, $bot = true)
            {
                $this->edits[] = ['page' => $page, 'data' => $data, 'summary' => $summary];
                $this->pages[$page] = $data;
                return true;
            }

            public function backlinks($page, $count = 500, &$continue = null, $filter = null)
            {
                $continue = null;
                return [];
            }
        };

        $wpapi = $this->wpapi;
        $GLOBALS['wpapi'] = $wpapi;
        $GLOBALS['wpq'] = new class ($wpapi) {
            public function __construct(private object $wpapi)
            {
            }

            public function getpage($page)
            {
                return $this->wpapi->pages[$page] ?? null;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->savedGlobals as $name => $value) {
            $GLOBALS[$name] = $value;
        }
    }

    // Build page text from a map of section title => body
    private static function buildPage(array $sections): string
    {
        $text = self::HEADER;
        foreach ($sections as $title => $body) {
            $text .= "== " . $title . " ==\n" . $body . "\n";
        }
        return $text;
    }

    // A signed talk page comment, padded to at least $size bytes
    private static function comment(int $i, int $size = 0): string
    {
        return str_pad(
            'Comment ' . $i . '. [[User:Example|Example]] ([[User talk:Example|talk]]) 12:00, 1 January 2026 (UTC)',
            $size,
            '.'
        );
    }

    // Sections, each with a single signed comment
    private static function staleSections(int $count, int $size = 0): array
    {
        $sections = [];
        for ($i = 1; $i <= $count; $i++) {
            $sections['Section ' . $i] = self::comment($i, $size);
        }
        return $sections;
    }

    // Add revisions to the page history, newest first, given ages in hours
    private function setHistory(array $revisions): void
    {
        $revid = 1000;
        foreach ($revisions as [$hoursAgo, $content]) {
            $this->wpapi->revisions[] = [
                'revid' => $revid--,
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - ($hoursAgo * 60 * 60)),
                'content' => $content,
            ];
        }
    }

    private function runArchive(array $options = []): void
    {
        $options = array_merge([
            'archiveprefix' => self::PAGE . '/Archive ',
            'format' => '%%i',
            'age' => 24,
            'minarchthreads' => 0,
            'minkeepthreads' => 0,
            'header' => '{{Talkarchive}}',
            'archivenow' => ['{{User:ClueBot III/ArchiveNow}}'],
            'headerlevel' => 2,
            'nogenerateindex' => 1,
            'maxkeepthreads' => 0,
            'maxkeepbytes' => 0,
            'transformheader' => '',
            'maxarchsize' => 0,
            'numberstart' => 1,
        ], $options);

        doarchive(
            self::PAGE,
            $options['archiveprefix'],
            $options['format'],
            $options['age'],
            $options['minarchthreads'],
            $options['minkeepthreads'],
            $options['header'],
            $options['archivenow'],
            $options['headerlevel'],
            $options['nogenerateindex'],
            $options['maxkeepthreads'],
            $options['maxkeepbytes'],
            $options['transformheader'],
            $options['maxarchsize'],
            $options['numberstart']
        );
    }

    // Archive the given sections with a history where none changed since before the age cutoff
    private function runStaleArchive(array $sections, array $options = []): void
    {
        $text = self::buildPage($sections);
        $this->setHistory([[1, $text], [48, $text]]);
        $this->runArchive($options);
    }

    private function editTo(string $page): ?string
    {
        foreach ($this->wpapi->edits as $edit) {
            if ($edit['page'] === $page) {
                return $edit['data'];
            }
        }
        return null;
    }

    private function sectionTitles(?string $text): array
    {
        if ($text === null) {
            return [];
        }
        $sections = splitintosections($text);
        unset($sections[0]);
        return array_keys($sections);
    }

    private function keptSections(): array
    {
        return $this->sectionTitles($this->editTo(self::PAGE));
    }

    private function archivedSections(string $archive = self::PAGE . '/Archive 1'): array
    {
        $archived = $this->sectionTitles($this->editTo($archive));
        sort($archived);
        return $archived;
    }

    private function assertNothingArchived(): void
    {
        $this->assertSame([], $this->wpapi->edits);
    }

    // age

    public function testUnchangedSectionsOlderThanAgeAreArchived(): void
    {
        $this->runStaleArchive(self::staleSections(3));

        $this->assertSame(['Section 1', 'Section 2', 'Section 3'], $this->archivedSections());
        $this->assertSame([], $this->keptSections());
        $this->assertStringStartsWith(self::HEADER, $this->editTo(self::PAGE));
    }

    public function testSectionsChangedWithinAgeAreKept(): void
    {
        $old = self::buildPage(self::staleSections(3));
        $sections = self::staleSections(3);
        $sections['Section 2'] .= "\n:Reply. [[User:Other|Other]] 12:00, 2 January 2026 (UTC)";
        $this->setHistory([[1, self::buildPage($sections)], [48, $old]]);

        $this->runArchive();

        $this->assertSame(['Section 1', 'Section 3'], $this->archivedSections());
        $this->assertSame(['Section 2'], $this->keptSections());
    }

    public function testSectionsAddedWithinAgeAreKept(): void
    {
        $old = self::buildPage(self::staleSections(2));
        $this->setHistory([[1, self::buildPage(self::staleSections(3))], [48, $old]]);

        $this->runArchive();

        $this->assertSame(['Section 1', 'Section 2'], $this->archivedSections());
        $this->assertSame(['Section 3'], $this->keptSections());
    }

    public function testNothingArchivedWhenNoRevisionIsOlderThanAge(): void
    {
        $text = self::buildPage(self::staleSections(3));
        $this->setHistory([[1, $text], [12, $text]]);

        $this->runArchive();

        $this->assertNothingArchived();
    }

    public function testAgeIsUsedToFindTheComparisonRevision(): void
    {
        $text = self::buildPage(self::staleSections(3));
        $this->setHistory([[1, $text], [48, $text]]);

        $this->runArchive(['age' => 72]);

        $this->assertNothingArchived();
    }

    // archivenow

    public function testArchiveNowArchivesSectionsChangedWithinAge(): void
    {
        $old = self::buildPage(self::staleSections(3));
        $sections = self::staleSections(3);
        $sections['Section 2'] .= ' {{User:ClueBot III/ArchiveNow}}';
        $this->setHistory([[1, self::buildPage($sections)], [2, $old]]);

        $this->runArchive();

        $this->assertSame(['Section 2'], $this->archivedSections());
        $this->assertSame(['Section 1', 'Section 3'], $this->keptSections());
    }

    public function testNothingArchivedWithinAgeWithoutArchiveNow(): void
    {
        $text = self::buildPage(self::staleSections(3));
        $this->setHistory([[1, $text], [2, $text]]);

        $this->runArchive();

        $this->assertNothingArchived();
    }

    public function testCustomArchiveNowReplacesDefault(): void
    {
        $sections = self::staleSections(2);
        $sections['Section 1'] .= ' {{User:ClueBot III/ArchiveNow}}';
        $sections['Section 2'] .= ' {{done}}';
        $this->setHistory([[1, self::buildPage($sections)]]);

        $this->runArchive(['archivenow' => ['{{done}}']]);

        $this->assertSame(['Section 2'], $this->archivedSections());
        $this->assertSame(['Section 1'], $this->keptSections());
    }

    public function testArchiveNowTemplateIsNeutralisedInArchive(): void
    {
        $sections = self::staleSections(1);
        $sections['Section 1'] .= ' {{User:ClueBot III/ArchiveNow}} {{resolved}}';
        $this->setHistory([[1, self::buildPage($sections)]]);

        $this->runArchive(['archivenow' => ['{{User:ClueBot III/ArchiveNow}}', '{{resolved']]);

        $archive = $this->editTo(self::PAGE . '/Archive 1');
        $this->assertStringContainsString('{{tlu|User:ClueBot III/ArchiveNow}}', $archive);
        $this->assertStringContainsString('{{tl|resolved}}', $archive);
        $this->assertStringNotContainsString('{{User:ClueBot III/ArchiveNow}}', $archive);
    }

    // minarchthreads

    public function testNothingArchivedBelowMinArchThreads(): void
    {
        $this->runStaleArchive(self::staleSections(2), ['minarchthreads' => 3]);

        $this->assertNothingArchived();
    }

    public function testArchivedAtMinArchThreads(): void
    {
        $this->runStaleArchive(self::staleSections(3), ['minarchthreads' => 3]);

        $this->assertSame(['Section 1', 'Section 2', 'Section 3'], $this->archivedSections());
    }

    // minkeepthreads

    public function testMinKeepThreadsKeepsNewestSections(): void
    {
        $this->runStaleArchive(self::staleSections(6), ['minkeepthreads' => 2]);

        $this->assertSame(['Section 1', 'Section 2', 'Section 3', 'Section 4'], $this->archivedSections());
        $this->assertSame(['Section 5', 'Section 6'], $this->keptSections());
    }

    public function testNothingArchivedWhenSectionCountIsAtMinKeepThreads(): void
    {
        $this->runStaleArchive(self::staleSections(5), ['minkeepthreads' => 5]);

        $this->assertNothingArchived();
    }

    public function testMinKeepThreadsTakesPrecedenceOverArchiveNow(): void
    {
        $sections = self::staleSections(3);
        $sections['Section 3'] .= ' {{User:ClueBot III/ArchiveNow}}';
        $this->runStaleArchive($sections, ['minkeepthreads' => 2]);

        $this->assertSame(['Section 1'], $this->archivedSections());
        $this->assertSame(['Section 2', 'Section 3'], $this->keptSections());
    }

    // maxkeepthreads

    public function testMaxKeepThreadsArchivesOldestSectionsOverLimit(): void
    {
        // Only the sections over the limit would be archived; all have recently changed
        $sections = self::staleSections(5);
        $this->setHistory([[1, self::buildPage($sections)]]);

        $this->runArchive(['maxkeepthreads' => 3]);

        $this->assertSame(['Section 1', 'Section 2'], $this->archivedSections());
        $this->assertSame(['Section 3', 'Section 4', 'Section 5'], $this->keptSections());
    }

    public function testNothingArchivedAtMaxKeepThreads(): void
    {
        $this->setHistory([[1, self::buildPage(self::staleSections(3))]]);

        $this->runArchive(['maxkeepthreads' => 3]);

        $this->assertNothingArchived();
    }

    public function testMaxKeepThreadsDoesNotArchiveBelowMinKeepThreads(): void
    {
        $this->setHistory([[1, self::buildPage(self::staleSections(6))]]);

        $this->runArchive(['maxkeepthreads' => 2, 'minkeepthreads' => 4]);

        $this->assertSame(['Section 1', 'Section 2'], $this->archivedSections());
        $this->assertSame(['Section 3', 'Section 4', 'Section 5', 'Section 6'], $this->keptSections());
    }

    // maxkeepbytes

    public function testMaxKeepBytesArchivesOldestSectionsOverLimit(): void
    {
        $this->setHistory([[1, self::buildPage(self::staleSections(4, 100))]]);

        // Each section's content is the trailing header newline, 100 bytes of body & a newline
        $this->runArchive(['maxkeepbytes' => 250]);

        $this->assertSame(['Section 1', 'Section 2'], $this->archivedSections());
        $this->assertSame(['Section 3', 'Section 4'], $this->keptSections());
    }

    public function testNothingArchivedUnderMaxKeepBytes(): void
    {
        $this->setHistory([[1, self::buildPage(self::staleSections(4, 100))]]);

        $this->runArchive(['maxkeepbytes' => 500]);

        $this->assertNothingArchived();
    }

    public function testMaxKeepBytesDoesNotArchiveBelowMinKeepThreads(): void
    {
        $this->setHistory([[1, self::buildPage(self::staleSections(4, 100))]]);

        $this->runArchive(['maxkeepbytes' => 50, 'minkeepthreads' => 3]);

        $this->assertSame(['Section 1'], $this->archivedSections());
        $this->assertSame(['Section 2', 'Section 3', 'Section 4'], $this->keptSections());
    }

    public function testMinKeepThreadsRespectedWithMaxKeepAndMinArchThreads(): void
    {
        // Config from Talk:Baháʼu'lláh, with a max keep that previously emptied the page
        $this->runStaleArchive(self::staleSections(6), [
            'minkeepthreads' => 5,
            'minarchthreads' => 2,
            'maxkeepthreads' => 1,
        ]);

        $this->assertNothingArchived();
    }

    // maxarchsize

    public function testArchivesAppendToExistingArchiveUnderMaxArchSize(): void
    {
        $this->wpapi->pages[self::PAGE . '/Archive 1'] = "{{Talkarchive}}\n== Existing ==\nOld\n";

        $this->runStaleArchive(self::staleSections(1), ['maxarchsize' => 15000]);

        $this->assertSame(['Existing', 'Section 1'], $this->archivedSections());
    }

    public function testArchivesToNextArchiveOverMaxArchSize(): void
    {
        $this->wpapi->pages[self::PAGE . '/Archive 1'] = str_repeat('x', 20000);

        $this->runStaleArchive(self::staleSections(1), ['maxarchsize' => 15000]);

        $this->assertNull($this->editTo(self::PAGE . '/Archive 1'));
        $this->assertSame(['Section 1'], $this->archivedSections(self::PAGE . '/Archive 2'));
        $this->assertStringStartsWith('{{Talkarchive}}', $this->editTo(self::PAGE . '/Archive 2'));
    }

    public function testArchivesSkipMultipleFullArchives(): void
    {
        $this->wpapi->pages[self::PAGE . '/Archive 3'] = str_repeat('x', 20000);
        $this->wpapi->pages[self::PAGE . '/Archive 4'] = str_repeat('x', 20000);

        $this->runStaleArchive(self::staleSections(1), ['maxarchsize' => 15000, 'numberstart' => 3]);

        $this->assertSame(['Section 1'], $this->archivedSections(self::PAGE . '/Archive 5'));
    }

    public function testMaxArchSizeIgnoredWhenTooSmall(): void
    {
        $this->wpapi->pages[self::PAGE . '/Archive 1'] = str_repeat('x', 9000);

        $this->runStaleArchive(self::staleSections(1), ['maxarchsize' => 5000]);

        $this->assertSame(['Section 1'], $this->archivedSections());
    }
}
