<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/attendeeeditoraccess.class.php';

final class AttendeeEditorAccessTest extends TestCase
{
    /** @return iterable Accounts and unrelated operational rights. */
    public static function actors(): iterable
    {
        yield 'global reservation manager' => [9, false, ['jem.attendees.manage'], true];
        yield 'administrator' => [9, false, ['core.admin'], true];
        yield 'editor alone' => [9, false, ['jem.events.edit'], false];
        yield 'backend access alone' => [9, false, ['core.manage', 'jem.events.access'], false];
        yield 'cashier alone' => [9, false, ['jem.tickets.pay'], false];
        yield 'gate alone' => [9, false, ['jem.tickets.admit'], false];
        yield 'invitation manager alone' => [9, false, ['jem.invitations.manage'], false];
        yield 'guest' => [0, false, ['jem.attendees.manage'], false];
        yield 'blocked manager' => [9, true, ['jem.attendees.manage'], false];
        yield 'unprivileged' => [9, false, [], false];
    }

    /** @return void Only the dedicated global permission grants reservation management. */
    #[DataProvider('actors')]
    public function testIndependentManagementPermission(int $id, bool $blocked, array $grants, bool $expected): void
    {
        $actor = new BookingManagerActor($id, $blocked, $grants);
        self::assertSame($expected, JemAttendeeEditorAccess::canManage($actor));
        $db = new BookingManagerDatabase();
        try {
            self::assertSame(7, JemAttendeeEditorAccess::assertReservation($db, $actor, 41));
            self::assertTrue($expected);
        } catch (DomainException $error) {
            self::assertFalse($expected);
            self::assertSame(403, $error->getCode());
            self::assertSame([], $db->queries, 'Deny before reading private registration data.');
        }
    }

    /** @return void Global scope includes another owner's event, but never a nonexistent event. */
    public function testScopeAndRevocation(): void
    {
        $actor = new BookingManagerActor(9, false, ['jem.attendees.manage']);
        $db = new BookingManagerDatabase();
        foreach ([7, 8] as $id) {
            $db->event = $id;
            self::assertSame($id, JemAttendeeEditorAccess::assertReservation($db, $actor, 41));
        }
        $actor->grants = [];
        $db->queries = [];
        try {
            JemAttendeeEditorAccess::assertReservation($db, $actor, 41);
            self::fail('Revoked permission must not be cached.');
        } catch (DomainException $error) {
            self::assertSame([], $db->queries);
        }
        $actor->grants = ['jem.attendees.manage'];
        $db->exists = false;
        $this->expectException(DomainException::class);
        JemAttendeeEditorAccess::assertReservation($db, $actor, 41);
    }
}

final class BookingManagerActor
{
    public function __construct(public int $id, public bool $block, public array $grants) {}
    public function authorise(string $action, string $asset): bool
    {
        return $asset === 'com_jem' && in_array($action, $this->grants, true);
    }
    public function can(...$args): bool { throw new LogicException('Content editing is not reservation permission.'); }
}

final class BookingManagerDatabase
{
    public array $queries = [];
    public int $event = 7;
    public bool $exists = true;
    public function setQuery($query): self { $this->queries[] = $query; return $this; }
    public function loadResult(): int { return $this->event; }
    public function loadObject(): ?object { return $this->exists ? (object) ['id' => $this->event, 'created_by' => 77] : null; }
}
