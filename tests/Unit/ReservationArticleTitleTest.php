<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Public article titles must agree across private reservation and ticket readers. */
final class ReservationArticleTitleTest extends TestCase
{
    /** @return iterable Article policy combinations applied to every affected reader. */
    public static function titleCases(): iterable
    {
        yield 'English' => [[], 'en-GB title'];
        yield 'Dutch' => [['sender' => 'nl-NL'], 'nl-NL title'];
        yield 'missing translation article fallback' => [['sender' => 'nl-NL', 'translation' => false], 'en-GB title'];
        yield 'missing translation event fallback' => [['sender' => 'nl-NL', 'translation' => false, 'fallback' => 'event'], 'Native event'];
        yield 'missing translation blank fallback' => [['sender' => 'nl-NL', 'translation' => false, 'fallback' => 'blank'], ''];
        yield 'no article' => [['linked' => 0], 'Native event'];
        yield 'information only' => [['usage' => 'information'], 'Native event'];
        yield 'title replacement disabled' => [['settings' => ['event_article_content_use_title' => 0]], 'Native event'];
        yield 'associated articles disabled' => [['settings' => ['event_use_associated_article' => 0]], 'Native event'];
        yield 'unpublished article' => [['published' => 0], 'Native event'];
        yield 'unpublished category' => [['category_published' => 0], 'Native event'];
        yield 'article restricted to actor' => [['article_access' => 3], 'Native event'];
        yield 'category restricted to actor' => [['category_access' => 3], 'Native event'];
        yield 'future article' => [['publish_up' => '2099-01-01 00:00:00'], 'Native event'];
        yield 'expired article' => [['publish_down' => '2001-01-01 00:00:00'], 'Native event'];
        yield 'empty viewer levels' => [['levels' => []], 'Native event'];
    }

    /** @return void The four readers follow the same policy and leave identity/history unchanged. */
    #[DataProvider('titleCases')]
    public function testReaders(array $case, string $expected): void
    {
        $result = $this->probe($case);
        foreach (['title', 'details', 'owner_pdf', 'lookup', 'invitation_pdf', 'invitation_view'] as $key) {
            self::assertSame($expected, $result[$key], $key);
        }
        foreach (['order', 'admission'] as $kind) {
            self::assertStringContainsString('>' . htmlspecialchars($expected, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ($kind === 'order' ? '</h1>' : '</h2>'), $result['layouts'][$kind]);
        }
        self::assertTrue($result['unchanged']);
        self::assertTrue($result['same_reference']);
        self::assertTrue($result['same_quantities']);
        self::assertTrue($result['missing_owner']);
        self::assertSame('Native event', $result['native_stored']);
    }

    /** @return void Both PDF types use the recipient language rather than the composing operator's. */
    public function testExplicitRecipientLanguage(): void
    {
        foreach ([['en-GB', 'nl-NL'], ['nl-NL', 'en-GB']] as [$operator, $recipient]) {
            $result = $this->probe(['sender' => $operator, 'document_language' => $recipient]);
            self::assertSame($operator . ' title', $result['details']);
            self::assertSame($operator . ' title', $result['lookup']);
            self::assertSame($recipient . ' title', $result['owner_pdf']);
            self::assertSame($recipient . ' title', $result['invitation_pdf']);
        }
    }

    /** @return void External invitations use real guest levels, not the actor or a hard-coded Public ID. */
    public function testExternalInvitationAccess(): void
    {
        $restricted = $this->probe(['guest' => true, 'article_access' => 3, 'levels' => [1, 3]]);
        self::assertSame('en-GB title', $restricted['owner_pdf']);
        self::assertSame('Native event', $restricted['invitation_pdf']);
        self::assertSame('Native event', $restricted['invitation_view']);
        $guest = $this->probe(['guest' => true, 'article_access' => 7, 'guest_levels' => [1, 7], 'document_language' => 'nl-NL']);
        self::assertSame('nl-NL title', $guest['invitation_pdf']);
        self::assertSame('en-GB title', $guest['invitation_view']);
        $empty = $this->probe(['guest' => true, 'guest_levels' => [], 'article_access' => 3]);
        self::assertSame('Native event', $empty['invitation_pdf']);
    }

    /** @return void Attachment producers carry language into data preparation and rendering. */
    public function testAttachmentLanguageBoundaries(): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php');
        self::assertStringContainsString('->document($row->reference, (int) $row->event, $owner, $languageTag)', $source);
        self::assertStringContainsString('->invitationDocument($row, $language->resolved)', $source);
        self::assertStringContainsString('->invitationDocument($registration, $language->resolved)', $source);
        $source = file_get_contents(JEM_TEST_ROOT . '/site/classes/ticketservice.class.php');
        self::assertStringContainsString("'event_title' => \$event->title", $source);
        self::assertStringNotContainsString('$event->title =', $source);
    }

    /** @return void The active language survives raw PDF and AJAX endpoints. */
    public function testFormLanguageBoundaries(): void
    {
        foreach (['site/views/registration/tmpl/default.php', 'site/views/invitation/tmpl/default.php', 'site/common/views/tmpl/ticket-desk.php'] as $file) {
            $source = file_get_contents(JEM_TEST_ROOT . '/' . $file);
            self::assertStringContainsString('lang=', $source);
            self::assertStringContainsString('rawurlencode(Factory::getApplication()->getLanguage()->getTag())', $source);
            self::assertStringContainsString("HTMLHelper::_('form.token')", $source);
        }
    }

    /** @param array $case Synthetic scenario. @return array Results from isolated real reader methods. */
    private function probe(array $case): array
    {
        if (!is_file(rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla library tree.');
        }
        $process = proc_open([PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/reservation_article_probe.php', JEM_TEST_ROOT],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([$case], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr($output, 0, 500));
        self::assertSame('', $errors);
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
