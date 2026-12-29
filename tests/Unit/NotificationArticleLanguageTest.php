<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Recipient language and article access must agree before a notification snapshot is created. */
final class NotificationArticleLanguageTest extends TestCase
{
    /** @return iterable Distinct language, fallback, publication and access cases. */
    public static function contentCases(): iterable
    {
        yield 'English actor Dutch recipient' => [[], 'nl-NL title', 'nl-NL intro full'];
        yield 'Dutch actor English recipient' => [['sender' => 'nl-NL', 'languages' => ['en-GB']], 'en-GB title', 'en-GB intro full'];
        yield 'fallback article' => [['translation' => false], 'en-GB title', 'en-GB intro full'];
        yield 'fallback event' => [['translation' => false, 'fallback' => 'event'], 'Native event', 'Native intro Native full'];
        yield 'fallback blank' => [['translation' => false, 'fallback' => 'blank'], '', ''];
        yield 'article access denied' => [['article_access' => 3], 'Native event', 'Native intro Native full'];
        yield 'category access denied' => [['category_access' => 3], 'Native event', 'Native intro Native full'];
        yield 'unpublished article' => [['published' => 0], 'Native event', 'Native intro Native full'];
        yield 'unpublished category' => [['category_published' => 0], 'Native event', 'Native intro Native full'];
        yield 'future publication' => [['publish_up' => '2099-01-01 00:00:00'], 'Native event', 'Native intro Native full'];
        yield 'expired publication' => [['publish_down' => '2000-01-01 00:00:00'], 'Native event', 'Native intro Native full'];
        yield 'no linked article' => [['linked' => 0], 'Native event', 'Native intro Native full'];
        yield 'information only' => [['usage' => 'information'], 'Native event', 'Native intro Native full'];
        yield 'disabled globally' => [['settings' => ['event_use_associated_article' => 0]], 'Native event', 'Native intro Native full'];
        yield 'native title' => [['settings' => ['event_article_content_use_title' => 0]], 'Native event', 'nl-NL intro full'];
        yield 'native intro' => [['settings' => ['event_article_content_use_introtext' => 0]], 'nl-NL title', 'Native intro full'];
        yield 'native full' => [['settings' => ['event_article_content_use_fulltext' => 0]], 'nl-NL title', 'nl-NL intro Native full'];
        yield 'blank keeps disabled fields' => [['translation' => false, 'fallback' => 'blank', 'settings' => ['event_article_content_use_title' => 0, 'event_article_content_use_fulltext' => 0]], 'Native event', 'Native full'];
        yield 'external guest levels' => [['guest' => true, 'guest_levels' => [1, 5], 'article_access' => 5], 'nl-NL title', 'nl-NL intro full'];
        yield 'guest cannot see registered content' => [['guest' => true, 'article_access' => 3], 'Native event', 'Native intro Native full'];
        yield 'empty access never uses actor' => [['levels' => [], 'article_access' => 3], 'Native event', 'Native intro Native full'];
        yield 'translated description' => [['article_intro' => '<p>Rock &amp; Pop</p>'], 'nl-NL title', "Rock & Pop\nfull"];
        yield 'missing event clears stale content' => [['event_id' => 999], '', ''];
    }

    /** @return void Real helper queries and configured fallback determine the new text. */
    #[DataProvider('contentCases')]
    public function testContent(array $case, string $title, string $description): void
    {
        $result = $this->probe([$case])[0];
        $output = $result['outputs'][0];
        self::assertSame($title, $output['event_title']);
        self::assertSame($description, $output['event_description']);
        foreach (['places', 'comment', 'event_url', 'reservation_url'] as $key) {
            self::assertSame($result['input'][$key], $output[$key]);
        }
        self::assertSame('Sender title', $result['input']['event_title']);
        self::assertSame([empty($case['guest']) ? 17 : 0], $result['loaded_users']);
        self::assertSame($case['sender'] ?? 'en-GB', $result['sender']);
    }

    /** @return void Recipient-specific work cannot change the object shared by a notification batch. */
    public function testSuccessiveRecipients(): void
    {
        $result = $this->probe([['languages' => ['nl-NL', 'en-GB', 'nl-NL']]])[0];
        self::assertSame(['nl-NL title', 'en-GB title', 'nl-NL title'], array_column($result['outputs'], 'event_title'));
        self::assertSame('Sender title', $result['input']['event_title']);
    }

    /** @return void Programme text is translated once and omitted when its access is unavailable. */
    public function testProgrammeContext(): void
    {
        $cases = [['parent' => true], ['parent' => true, 'parent_access' => 3],
            ['parent' => true, 'parent_category_access' => 3],
            ['parent' => true, 'translation' => false, 'fallback' => 'blank']];
        $results = $this->probe($cases);
        self::assertSame('nl-NL title (programma: nl-NL programme)', $results[0]['outputs'][0]['event_title']);
        self::assertSame('nl-NL title', $results[1]['outputs'][0]['event_title']);
        self::assertSame('nl-NL title', $results[2]['outputs'][0]['event_title']);
        self::assertSame('', $results[3]['outputs'][0]['event_title']);
    }

    /** @return void Only supplied event fields change; unrelated notifications remain untouched. */
    public function testPartialTokensAndNoEvent(): void
    {
        $cases = [['values' => ['event_title' => 'old', 'places' => 3]],
            ['values' => ['event_description' => 'old', 'places' => 3]],
            ['values' => ['comment' => 'unchanged']], ['event_id' => 0]];
        $results = $this->probe($cases);
        self::assertSame(['event_title' => 'nl-NL title', 'places' => 3], $results[0]['outputs'][0]);
        self::assertSame(['event_description' => 'nl-NL intro full', 'places' => 3], $results[1]['outputs'][0]);
        foreach ([2, 3] as $index) {
            self::assertSame($results[$index]['input'], $results[$index]['outputs'][0]);
            self::assertSame([], $results[$index]['loaded_users']);
        }
    }

    /** @return iterable Message producers that must apply the same policy before rendering. */
    public static function producers(): iterable
    {
        foreach (['_deliverPersistedNotification', '_sendSubmissionNotification', 'onJemInvitationNotification', 'onJemRegistrationRelocated', 'createReminder'] as $method) {
            yield $method => [$method];
        }
    }

    /** @return void Execute each real producer's preparation call, including invitation session titles. */
    #[DataProvider('producers')]
    public function testProducerPreparation(string $method): void
    {
        $result = $this->probe([['producer' => $method]])[0]['producer'];
        self::assertSame($method === 'onJemInvitationNotification' ? 2 : 1, $result['calls']);
        self::assertSame('nl-NL title', $result['values']['event_title']);
        self::assertSame('nl-NL intro full', $result['values']['event_description']);
        if ($method === 'onJemInvitationNotification') {
            self::assertSame(['event_title' => 'nl-NL title'], $result['session']);
        }
    }

    /** @return void Actual persisted delivery captures recipient text and keeps booking identity. */
    public function testPersistedDelivery(): void
    {
        $result = $this->probe([['pipeline' => true]])[0];
        self::assertTrue($result['delivered']);
        self::assertSame('nl-NL title', $result['snapshot']['subject']);
        self::assertSame('nl-NL intro full', $result['snapshot']['body']);
        self::assertSame('nl-NL', $result['snapshot']['resolved_language']);
        self::assertSame(7, $result['snapshot']['registration_id']);
        self::assertSame(2, $result['snapshot']['revision']);
        self::assertSame($result['input'], $result['shared_after']);
        self::assertSame(2, $result['snapshot']['payload']['values']['places']);
    }

    /** @return void Retry keeps its stored snapshot; the existing resend route creates a new one. */
    public function testRetryAndResendBoundaryRemainsSeparate(): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php');
        preg_match('/    public function onJemNotificationAction\(.*?^    }/ms', $source, $match);
        self::assertStringContainsString('retryStored(', $match[0]);
        self::assertStringContainsString('$snapshot->body', $match[0]);
        self::assertStringContainsString('return $this->onEventUserRegistered(', $match[0]);
        self::assertStringNotContainsString('localiseEventValues', $match[0]);
    }

    /** @return array Results from isolated production methods, real SQL and controlled mail transport. */
    private function probe(array $cases): array
    {
        if (!is_file(rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\') . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to a Joomla library tree.');
        }
        $process = proc_open([PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/notification_article_probe.php', JEM_TEST_ROOT],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr($output, 0, 500));
        self::assertSame('', $errors);
        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($cases), $results);
        return $results;
    }
}
