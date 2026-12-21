<?php

declare(strict_types=1);

namespace JemProject\Tests\FrontendRecurringEdit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Exercise the model's real pre-save checks with a frontend edit-own account. */
final class FrontendRecurringEditTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/frontendaccess.class.php';
        $source = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');
        $start = strpos($source, '// Prepare complete rows before saving:');
        self::assertIsInt($start);
        $start = strpos($source, 'foreach ($events as $event)', $start);
        self::assertIsInt($start);
        $end = strpos($source, 'if (!$this->validateSpecialDayEventDates($event))', $start);
        self::assertIsInt($end);
        $checks = substr($source, $start, $end - $start);
        $methods = '';
        foreach (['canReplaceRecurrenceChild', 'protectFrontendFeaturedData'] as $name) {
            self::assertSame(1, preg_match('/protected function ' . $name . '\(.*?^    \}/ms', $source, $match));
            $methods .= $match[0];
        }

        eval('namespace ' . __NAMESPACE__ . '; use \RuntimeException; use \JemFrontendAccess;'
            . 'final class Model extends Boundary {' . $methods
            . 'public function checked(array $events, ?StoredEvent $existingEvent): array {'
            . '$backend = false; $data = $events[0]; $result = [];'
            . $checks . '$result[] = $event; } return $result; }}');
    }

    protected function setUp(): void
    {
        JemFactory::$user = new Actor();
    }

    public static function occurrences(): iterable
    {
        yield 'root' => [10, 0];
        yield 'single child' => [11, 10];
    }

    #[DataProvider('occurrences')]
    public function testAuthorCanSaveAnEditWithoutResubmittingOwnership(int $id, int $parent): void
    {
        $stored = new StoredEvent($id);
        $data = ['id' => $id, 'recurrence_first_id' => $parent, 'cats' => [2], 'title' => 'Updated'];
        if ($parent === 0) {
            $data['access'] = 1;
        }
        $model = new Model();
        $model->stored = $stored;
        $submitted = $data + ['published' => 1, 'publish_up' => '2030-01-01 10:00:00'];

        self::assertSame([$data], $model->checked([$submitted], $stored));
    }

    public function testRootAndOwnedChildKeepSeparateIdentities(): void
    {
        $root = ['id' => 10, 'cats' => [2], 'title' => 'Updated'];
        $child = ['id' => 11, 'recurrence_first_id' => 10, 'created_by' => 17, 'access' => 1] + $root;
        $events = [$root, $child];

        self::assertSame($events, (new Model())->checked($events, new StoredEvent(10)));
    }

    public function testWiderEditGrantStillAllowsAnotherAuthorsRecord(): void
    {
        JemFactory::$user->editAll = true;
        $data = ['id' => 10, 'cats' => [2], 'access' => 1, 'title' => 'Updated'];
        self::assertSame([$data], (new Model())->checked([$data], new StoredEvent(10, 42)));
    }

    public static function deniedEdits(): iterable
    {
        yield 'different owner' => [new StoredEvent(10, 42)];
        yield 'inaccessible stored event' => [new StoredEvent(10, 17, 3)];
        yield 'missing event' => [null];
        yield 'different record' => [new StoredEvent(99)];
        yield 'invalid category' => [new StoredEvent(10), [9]];
        yield 'another author owns an affected child' => [new StoredEvent(10), [2], true];
    }

    #[DataProvider('deniedEdits')]
    public function testPermissionErrorsAreDistinctFromSeriesMembership(
        ?StoredEvent $stored,
        array $categories = [2],
        bool $otherChild = false
    ): void {
        $events = [['id' => 10, 'access' => 1, 'cats' => $categories]];
        if ($otherChild) {
            $events[] = ['id' => 11, 'recurrence_first_id' => 10, 'created_by' => 42, 'access' => 1, 'cats' => [2]];
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('COM_JEM_RECURRENCE_CHANGE_PERMISSION');
        (new Model())->checked($events, $stored);
    }
}

class Boundary
{
    public StoredEvent $stored;

    protected function getTable(): StoredEvent
    {
        return $this->stored;
    }

    protected function getEventCategoryIds(int $id): array
    {
        return [2];
    }

    protected function normaliseEventCategoryIds(array $cats): array
    {
        return $cats;
    }

    protected function validateEventCategoryIds(array $cats): bool
    {
        return $cats === [2];
    }
}

final class StoredEvent
{
    public function __construct(public int $id, public int $created_by = 17, public int $access = 1)
    {
    }

    public function getProperties(): array
    {
        return get_object_vars($this);
    }

    public function load(int $id): bool
    {
        return $id === $this->id;
    }
}

final class Actor
{
    public bool $editAll = false;

    public function getAuthorisedViewLevels(): array
    {
        return [1];
    }

    public function can(string $operation, string $type, int $id, int $owner): bool
    {
        return $operation === 'edit' && ($this->editAll || $owner === 17);
    }
}

final class JemFactory
{
    public static Actor $user;

    public static function getUser(): Actor
    {
        return self::$user;
    }
}

final class Factory
{
    public static function getApplication(): self
    {
        return new self();
    }

    public function isClient(string $client): bool
    {
        return $client === 'site';
    }
}

final class Text
{
    public static function _(string $key): string
    {
        return $key;
    }
}
