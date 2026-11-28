<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/orderfeedback.class.php';

/** Delivery feedback reports the holder's recorded outcome rather than assuming mail was sent. */
final class OrderFeedbackTest extends TestCase
{
    /** @return iterable<string, array> Delivery states and their user-facing message key. */
    public static function outcomes(): iterable
    {
        yield 'sent' => [['sent'], 'COM_JEM_ORDER_EMAIL_SENT'];
        yield 'failed' => [['failed'], 'COM_JEM_ORDER_NOTIFICATION_FAILED'];
        yield 'disabled' => [[], 'COM_JEM_ORDER_EMAIL_NOT_CREATED'];
        yield 'queued' => [['queued'], 'COM_JEM_ORDER_EMAIL_PENDING'];
        yield 'processing' => [['processing'], 'COM_JEM_ORDER_EMAIL_PENDING'];
        yield 'scheduled' => [['scheduled'], 'COM_JEM_ORDER_EMAIL_PENDING'];
        yield 'cancelled' => [['cancelled'], 'COM_JEM_ORDER_EMAIL_NOT_CREATED'];
        yield 'retry sent' => [['sent', 'failed'], 'COM_JEM_ORDER_EMAIL_SENT'];
    }

    /** @param array $states Stored mail states. @param string $expected Translation key. @return void */
    #[DataProvider('outcomes')]
    public function testFeedbackUsesTheCorrectDeliveryEvidence(array $states, string $expected): void
    {
        $db = new class ($states) {
            public string $query = '';
            public function __construct(private array $states) {}
            public function setQuery(string $query): self { $this->query = $query; return $this; }
            public function loadColumn(): array { return $this->states; }
        };
        self::assertSame($expected, JemOrderFeedback::notification($db, 11, 2, 42));
        self::assertStringContainsString('registration_id=11', $db->query);
        self::assertStringContainsString('registration_revision=2', $db->query);
        self::assertStringContainsString('recipient_user_id=42', $db->query);
        self::assertStringContainsString("recipient_type='user'", $db->query);
        self::assertStringContainsString('reminder_definition_id IS NULL', $db->query);
    }
}
