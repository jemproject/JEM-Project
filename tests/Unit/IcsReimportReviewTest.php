<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual parser, recurrence adapter, review and add-only filter; no persistence substitutes. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IcsReimportReviewTest extends TestCase
{
    private object $controller;

    /** @return void Load production code against Joomla libraries without a database. */
    protected function setUp(): void
    {
        if (!getenv('JEM_TEST_JOOMLA_ROOT')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to the local Joomla libraries.');
        }
        require_once JEM_TEST_ROOT . '/tests/Support/special_day_environment.php';
        require JEM_TEST_ROOT . '/tests/Support/ics_import_environment.php';
        $this->controller = new class extends JemControllerImport {
            public function __construct() {}
            protected function addImportLogEntry($key, $message, $priority = \Joomla\CMS\Log\Log::INFO, $normaliseHeader = true) {}
        };
    }

    /** @param string $properties VEVENT properties. @param string $uid Source identity. @return string ICS event. */
    private function event(string $properties, string $uid = 'partner@example.test'): string
    {
        return "BEGIN:VEVENT\r\nUID:$uid\r\nSUMMARY:Lecture\r\n" . str_replace("\n", "\r\n", $properties) . "\r\nEND:VEVENT\r\n";
    }

    /** @param string $events ICS content. @param array $options Overrides. @return array Actual normalised preview. */
    private function preview(string $events, array $options = []): array
    {
        $file = tempnam(sys_get_temp_dir(), 'ics2540');
        file_put_contents($file, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $events . "END:VCALENDAR\r\n");
        try {
            return (new ReflectionMethod($this->controller, 'buildExternalIcsPreview'))->invoke($this->controller,
                ['tmp_name' => $file], $options + ['mode' => 'standard', 'published' => 1, 'publish_up' => '',
                    'locid' => 0, 'type_id' => 0, 'language' => '*', 'catid' => 1, 'category_label' => 'Tests',
                    'type_label' => '', 'venue_label' => '', 'language_label' => 'All', 'review_changes' => true,
                    'ics_source' => 'Partner calendar']);
        } finally {
            unlink($file);
        }
    }

    /** @param array $preview Normalised rows. @return array Previously stored baseline values. */
    private function stored(array $preview): array
    {
        return array_map(static fn (array $row, int $i): array => JemImportIcsReview::incoming($row)
            + ['id' => $i + 100, 'metadata' => $row[7], 'version' => 1, 'modified' => null],
            $preview['records'], array_keys($preview['records']));
    }

    /** @return void Exact duplicates remain unchanged; changed values are explicitly reviewed. */
    public function testChangedTimeAndDefaultImportDoNotOverwriteOrDuplicate(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nSEQUENCE:1"));
        $index = JemImportIcsReview::index($this->stored($first));
        $same = JemImportIcsReview::preview($first, $index, true);
        self::assertSame('unchanged', $same['records'][0]['_jem_ics_review']['action']);
        self::assertSame(0, $same['valid_count']);
        $revised = $this->preview($this->event("DTSTART:20261206T200000Z\nSEQUENCE:2"));
        $review = JemImportIcsReview::preview($revised, $index, true);
        self::assertTrue($review['records'][0]['_jem_ics_review']['eligible']);
        self::assertSame(['19:30:00', '20:00:00'], $review['records'][0]['_jem_ics_review']['changes']['times']);
        $known = []; $skipped = 0;
        $args = [$review['records'], &$known, &$skipped];
        $filtered = (new ReflectionMethod($this->controller, 'filterImportedIcsRecords'))->invokeArgs($this->controller, $args);
        self::assertSame([], $filtered);
        self::assertSame(1, $skipped);
        self::assertFalse(JemImportIcsReview::preview($revised, $index)['records'][0]['_jem_ics_review']['eligible']);
    }

    /** Values emitted by the ICS reader and the browser after saving without edits. */
    public static function editorDescriptions(): iterable
    {
        yield 'paragraph' => ['Lunch', '<p>Lunch</p>'];
        yield 'plain textarea' => ['Lunch\nWater', "Lunch<br />\r\nWater"];
        yield 'TinyMCE breaks' => ['Lunch\n\nWater', '<p>Lunch<br><br>Water</p>'];
        yield 'emphasis' => ['<b>Lunch</b><br><i>Water</i>', '<p><strong>Lunch</strong><br><em>Water</em></p>'];
        yield 'two paragraphs' => ['<p>Lunch</p><p>Water</p>', "<p>Lunch</p>\r\n<p>Water</p>"];
        yield 'list' => ['<ul><li>Lunch</li></ul>', "<ul>\r\n<li>Lunch</li>\r\n</ul>"];
    }

    /** Compare editor output without rewriting the description or weakening the preview lock. */
    #[DataProvider('editorDescriptions')]
    public function testEditorFormattingDoesNotBlockCalendarChanges(string $description, string $saved): void
    {
        $first = $this->preview($this->event("DTSTART:20270301T100000Z\nDESCRIPTION:$description"));
        $stored = $this->stored($first)[0];
        $before = JemImportIcsReview::fingerprint($stored);
        $stored['introtext'] = $saved;
        self::assertNotSame($before, JemImportIcsReview::fingerprint($stored));
        $index = JemImportIcsReview::index([$stored]);
        $same = JemImportIcsReview::preview($first, $index);
        self::assertSame('unchanged', $same['records'][0]['_jem_ics_review']['action']);

        $moved = $this->preview($this->event("DTSTART:20270301T130000Z\nSEQUENCE:1\nDESCRIPTION:$description"));
        self::assertFalse(JemImportIcsReview::preview($moved, $index)['records'][0]['_jem_ics_review']['eligible']);
        $move = JemImportIcsReview::preview($moved, $index, true)['records'][0]['_jem_ics_review'];
        self::assertTrue($move['eligible']);
        self::assertSame(['times' => ['10:00:00', '13:00:00']], $move['changes']);

        $cancel = $this->preview($this->event("STATUS:CANCELLED\nSEQUENCE:2"));
        $review = JemImportIcsReview::preview($cancel, $index, true)['records'][0]['_jem_ics_review'];
        self::assertTrue($review['eligible']);
        self::assertSame(['event_status' => ['scheduled', 'cancelled']], $review['changes']);
    }

    /** Changes to actual content, layout or attributes must still require manual review. */
    public static function localDescriptions(): iterable
    {
        yield 'added word' => ['Lunch', '<p>Late lunch</p>'];
        yield 'new emphasis' => ['Lunch', '<p><i>Lunch</i></p>'];
        yield 'removed break' => ['Lunch\nWater', '<p>Lunch Water</p>'];
        yield 'paragraph split' => ['Lunch Water', '<p>Lunch</p><p>Water</p>'];
        yield 'non-breaking space' => ['Lunch Water', "<p>Lunch\u{a0}Water</p>"];
        yield 'preformatted' => ['<pre>A  B</pre>', '<pre>A B</pre>'];
        yield 'attribute' => ['<a title="A  B">Lunch</a>', '<a title="A B">Lunch</a>'];
        yield 'inline style' => ['<p style="white-space:pre">A  B</p>', '<p style="white-space:pre">A B</p>'];
    }

    #[DataProvider('localDescriptions')]
    public function testMeaningfulDescriptionChangesAreStillLocal(string $original, string $edited): void
    {
        $first = $this->preview($this->event('DTSTART:20270301T100000Z'));
        $cancel = $this->preview($this->event("STATUS:CANCELLED\nSEQUENCE:1"))['records'][0];
        foreach (['introtext', 'fulltext'] as $field) {
            $stored = $this->stored($first)[0];
            $stored[$field] = $original;
            $metadata = JemImportIcsReview::metadata($stored['metadata']);
            $metadata['jem_ics_import']['baseline'] = JemImportIcsReview::baseline($stored);
            $stored['metadata'] = json_encode($metadata, JSON_THROW_ON_ERROR);
            $stored[$field] = $edited;
            $review = JemImportIcsReview::review($cancel, $stored);
            self::assertSame('LOCAL', $review['reason'], $field);
            self::assertFalse($review['eligible']);
        }
    }

    /** Verify a pre-upgrade baseline exactly, even when a cancellation omits the description. */
    public function testLegacyDescriptionRequiresProofOfOriginalValues(): void
    {
        $cancel = $this->preview($this->event("STATUS:CANCELLED\nSEQUENCE:1"))['records'][0];
        foreach (['Lunch\nWater' => '<p>Lunch<br>Water</p>', 'Lunch   Water' => '<p>Lunch Water</p>'] as $source => $saved) {
            $first = $this->preview($this->event("DTSTART:20270301T100000Z\nDESCRIPTION:$source"));
            $stored = $this->stored($first)[0];
            $metadata = JemImportIcsReview::metadata($stored['metadata']);
            $metadata['jem_ics_import']['baseline'] = hash(
                'sha256',
                json_encode(JemImportIcsReview::values($stored), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            );
            $stored['metadata'] = json_encode($metadata, JSON_THROW_ON_ERROR);
            self::assertTrue(JemImportIcsReview::review($cancel, $stored)['eligible']);
            $stored['introtext'] = $saved;
            $moved = $this->preview($this->event("DTSTART:20270301T130000Z\nSEQUENCE:1\nDESCRIPTION:$source"));
            self::assertTrue(JemImportIcsReview::review($moved['records'][0], $stored)['eligible']);
            $review = JemImportIcsReview::review($cancel, $stored);
            self::assertSame($source === 'Lunch\nWater' ? 'CANCELLATION' : 'LOCAL', $review['reason']);
        }
    }

    /** @return void UID-only cancellation is visible, never created, and matched only to known imports. */
    public function testCancellationWithoutDatesAndUnknownUid(): void
    {
        $first = $this->preview($this->event('DTSTART:20261206T193000Z'));
        $cancel = $this->preview($this->event("STATUS:CANCELLED\nSEQUENCE:2"));
        self::assertSame(0, $cancel['error_count']);
        self::assertSame(0, $cancel['valid_count']);
        $review = JemImportIcsReview::preview($cancel, JemImportIcsReview::index($this->stored($first)), true);
        $change = $review['records'][0]['_jem_ics_review'];
        self::assertSame('cancelled', $change['action']);
        self::assertSame(['event_status' => ['scheduled', 'cancelled']], $change['changes']);
        self::assertTrue($change['eligible']);
        $unknown = JemImportIcsReview::preview($cancel, JemImportIcsReview::index([]), true);
        self::assertSame('ignored', $unknown['records'][0]['_jem_ics_review']['action']);
        self::assertFalse($unknown['records'][0]['_jem_ics_review']['eligible']);
    }

    /** @return iterable Local and provenance conflicts must block updates. */
    public static function conflicts(): iterable
    {
        yield 'local title' => ['title', 'Local description', 'LOCAL'];
        yield 'local time' => ['times', '21:00:00', 'LOCAL'];
        yield 'local status' => ['event_status', 'postponed', 'LOCAL'];
        yield 'native recurrence' => ['recurrence_first_id', 50, 'LOCAL_MANAGEMENT'];
        yield 'price areas' => ['pricing_mode', 'multiple', 'LOCAL_MANAGEMENT'];
        yield 'venue profile' => ['venue_profile_id', 8, 'LOCAL_MANAGEMENT'];
        yield 'per day schedule' => ['attribs', '{"event_schedule":{"version":1,"mode":"per_day","days":[]}}', 'LOCAL_MANAGEMENT'];
        yield 'physical layout' => ['venue_allocation_mode', 'layout', 'LOCAL_MANAGEMENT'];
    }

    /** @param string $field Stored field. @param mixed $value Local edit. @param string $reason Expected conflict. @return void */
    #[DataProvider('conflicts')]
    public function testLocalChangesAreProtected(string $field, $value, string $reason): void
    {
        $first = $this->preview($this->event('DTSTART:20261206T193000Z'));
        $stored = $this->stored($first);
        $stored[0][$field] = $value;
        $revised = $this->preview($this->event('DTSTART:20261206T200000Z'));
        $review = JemImportIcsReview::preview($revised, JemImportIcsReview::index($stored), true)['records'][0]['_jem_ics_review'];
        self::assertFalse($review['eligible']);
        self::assertSame($reason, $review['reason']);
    }

    /** @return void Legacy imports, different sources and older revisions cannot be overwritten. */
    public function testProvenanceAndRevisionGuards(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nSEQUENCE:2"));
        $stored = $this->stored($first);
        foreach ([['', 3, 'LEGACY'], ['Another calendar', 3, 'SOURCE'], ['Partner calendar', 1, 'STALE']] as [$source, $sequence, $reason]) {
            $revised = $this->preview($this->event("DTSTART:20261206T200000Z\nSEQUENCE:$sequence"), ['ics_source' => $source]);
            $review = JemImportIcsReview::preview($revised, JemImportIcsReview::index($stored), true)['records'][0]['_jem_ics_review'];
            self::assertFalse($review['eligible']);
            self::assertSame($reason, $review['reason']);
        }
        $meta = JemImportIcsReview::metadata($stored[0]['metadata']);
        unset($meta['jem_ics_import']);
        $stored[0]['metadata'] = json_encode($meta);
        $review = JemImportIcsReview::preview($revised, JemImportIcsReview::index($stored), true)['records'][0]['_jem_ics_review'];
        self::assertSame('LEGACY', $review['reason']);
    }

    /** @return void A moved recurrence master must not create replacement slots with new IDs. */
    public function testMovedRecurringMasterCannotCreateDuplicates(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nRRULE:FREQ=WEEKLY;COUNT=3"));
        $revised = $this->preview($this->event("DTSTART:20261206T200000Z\nRRULE:FREQ=WEEKLY;COUNT=3"));
        $review = JemImportIcsReview::preview($revised, JemImportIcsReview::index($this->stored($first)), true);
        self::assertSame(0, $review['valid_count']);
        self::assertCount(3, $review['records']);
        foreach ($review['records'] as $record) {
            self::assertSame('SERIES', $record['_jem_ics_review']['reason']);
            self::assertFalse($record['_jem_ics_review']['eligible']);
        }
    }

    /** @return void Detached first-slot cancellation and whole-series cancellations retain exact identities. */
    public function testSeriesCancellationsRespectOriginalSlotsAndWindow(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nRRULE:FREQ=WEEKLY;COUNT=3"));
        $index = JemImportIcsReview::index($this->stored($first));
        $detached = $this->preview($this->event("RECURRENCE-ID:20261206T193000Z\nSTATUS:CANCELLED\nSEQUENCE:2"));
        $review = JemImportIcsReview::preview($detached, $index, true);
        self::assertCount(1, $review['records']);
        self::assertSame(100, $review['records'][0]['_jem_ics_review']['id']);
        self::assertTrue($review['records'][0]['_jem_ics_review']['eligible']);
        $whole = $this->preview($this->event("STATUS:CANCELLED\nSEQUENCE:2"));
        $review = JemImportIcsReview::preview($whole, $index, true);
        self::assertCount(3, $review['records']);
        self::assertSame([100, 101, 102], array_column(array_column($review['records'], '_jem_ics_review'), 'id'));
        $whole['ics_from'] = '2026-12-13'; $whole['ics_to'] = '2026-12-13';
        self::assertCount(1, JemImportIcsReview::preview($whole, $index, true)['records']);
    }

    /** @return void Duplicate stored identities are conflicts, including cancellation messages. */
    public function testAmbiguousStoredIdentityIsNeverSelectedAutomatically(): void
    {
        $first = $this->preview($this->event('DTSTART:20261206T193000Z'));
        $stored = $this->stored($first); $stored[] = array_replace($stored[0], ['id' => 101]);
        foreach (['DTSTART:20261206T200000Z', 'STATUS:CANCELLED'] as $properties) {
            $review = JemImportIcsReview::preview($this->preview($this->event($properties)), JemImportIcsReview::index($stored), true);
            self::assertSame('DUPLICATE', $review['records'][0]['_jem_ics_review']['reason']);
            self::assertFalse($review['records'][0]['_jem_ics_review']['eligible']);
        }
    }

    /** @return void A series imported after preview cannot make changed slots look new at commit. */
    public function testNewOnlyCommitRechecksCurrentImportedSeries(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nRRULE:FREQ=WEEKLY;COUNT=2"));
        $later = $this->preview($this->event("DTSTART:20261206T200000Z\nRRULE:FREQ=WEEKLY;COUNT=2"));
        $earlyPreview = JemImportIcsReview::preview($later, JemImportIcsReview::index([]));
        self::assertSame(2, $earlyPreview['valid_count']);
        $known = []; $skipped = 0;
        $args = [$earlyPreview['records'], &$known, &$skipped, JemImportIcsReview::index($this->stored($first))];
        $filtered = (new ReflectionMethod($this->controller, 'filterImportedIcsRecords'))->invokeArgs($this->controller, $args);
        self::assertSame([], $filtered);
        self::assertSame(2, $skipped);
    }

    /** @return void A moved detached instance matches its original date, even for the first series occurrence. */
    public function testDetachedMovedInstancePreservesItsOriginalTarget(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nRRULE:FREQ=WEEKLY;COUNT=3"));
        $moved = $this->preview($this->event("DTSTART:20261207T203000Z\nRECURRENCE-ID:20261206T193000Z\nSEQUENCE:2"));
        $review = JemImportIcsReview::preview($moved, JemImportIcsReview::index($this->stored($first)), true);
        self::assertSame(100, $review['records'][0]['_jem_ics_review']['id']);
        self::assertTrue($review['records'][0]['_jem_ics_review']['eligible']);
        self::assertSame(['2026-12-06', '2026-12-07'], $review['records'][0]['_jem_ics_review']['changes']['dates']);
    }

    /** @return void Invalid input remains visible beside a valid cancellation. */
    public function testValidationFailuresAreNotHiddenByReview(): void
    {
        $invalid = str_replace('SUMMARY:Lecture', 'SUMMARY:', $this->event('DTSTART:20261206T193000Z', 'invalid@example.test'));
        $preview = $this->preview($invalid . $this->event('STATUS:CANCELLED'));
        $review = JemImportIcsReview::preview($preview, JemImportIcsReview::index([]), true);
        self::assertSame(1, $review['error_count']);
        self::assertCount(2, $review['rows']);
        self::assertCount(1, $review['records']);
    }

    /** @return void Review permissions hide the old private content as well as blocking the update. */
    public function testDeniedReviewDoesNotDiscloseStoredContent(): void
    {
        $first = $this->preview($this->event('DTSTART:20261206T193000Z'));
        $stored = $this->stored($first);
        $stored[0]['title'] = 'PRIVATE_LOCAL_CONTENT';
        $next = $this->preview($this->event('DTSTART:20261206T200000Z'));
        $review = JemImportIcsReview::preview($next, JemImportIcsReview::index($stored), true, static fn (): bool => false);
        self::assertSame('PERMISSION', $review['records'][0]['_jem_ics_review']['reason']);
        self::assertFalse($review['records'][0]['_jem_ics_review']['eligible']);
        self::assertStringNotContainsString('PRIVATE_LOCAL_CONTENT', json_encode($review['rows']));
    }

    /** @return void Long descriptions must not overflow the metadata TEXT column. */
    public function testBaselineDoesNotDuplicateDescriptionContent(): void
    {
        $first = $this->preview($this->event("DTSTART:20261206T193000Z\nDESCRIPTION:" . str_repeat('Long description ', 4000)));
        self::assertLessThan(1500, strlen($first['records'][0][7]));
        self::assertSame(64, strlen(JemImportIcsReview::metadata($first['records'][0][7])['jem_ics_import']['baseline']));
    }
}
