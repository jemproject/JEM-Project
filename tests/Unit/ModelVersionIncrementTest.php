<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Execute the current prepare methods without a site session or database writes. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ModelVersionIncrementTest extends TestCase
{
    /** @return iterable<string, array{string, bool, mixed, int}> Initial and existing numeric versions. */
    public static function versions(): iterable
    {
        foreach (['event', 'venue'] as $model) {
            foreach (['empty' => ['', 1], 'null' => [null, 1], 'zero' => [0, 1],
                'integer' => [2, 3], 'string zero' => ['0', 1], 'string integer' => ['5', 6],
                'padded' => ['005', 6], 'existing' => [1000, 1001]] as $name => [$input, $expected]) {
                yield "$model $name" => [$model, true, $input, $expected];
            }
            yield "$model absent" => [$model, false, null, 1];
        }
    }

    /**
     * Check the real method body, capturing PHP diagnostics without suppressing them.
     * @param string $model Event or venue source.
     * @param bool $present Whether the record contains the version property.
     * @param mixed $input Submitted or stored version.
     * @param int $expected Next numeric version.
     * @return void
     */
    #[DataProvider('versions')]
    public function testVersionProgression(string $model, bool $present, mixed $input, int $expected): void
    {
        $source = file_get_contents(JEM_TEST_ROOT . '/admin/models/' . $model . '.php');
        $methods = $this->sourceMethod($source, '_prepareTable');
        if ($model === 'venue') {
            $methods .= $this->sourceMethod($source, 'normaliseCoordinates');
        }
        eval('use VersionIncrementTestFactory as Factory; final class VersionIncrementPreparedModel {'
            . 'protected bool $preserveOccurrenceTimes = false;' . $methods . '}');
        $record = (object) ['title' => 'A &amp; B', 'venue' => 'C &amp; D',
            'latitude' => '40.4', 'longitude' => '-3.7'];
        if ($present) {
            $record->version = $input;
        }
        $errors = [];
        set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
            $errors[] = [$severity, $message];
            return true;
        }, E_ALL);
        try {
            $method = new ReflectionMethod(VersionIncrementPreparedModel::class, '_prepareTable');
            $method->invoke(new VersionIncrementPreparedModel(), $record);
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $errors);
        self::assertSame($expected, $record->version);
        self::assertSame($model === 'event' ? 'A & B' : 'C & D', $record->{$model === 'event' ? 'title' : 'venue'});
        if ($model === 'event') {
            self::assertSame('10:30', $record->times);
            self::assertSame('12:00', $record->endtimes);
        } else {
            self::assertSame(['40.4', '-3.7'], [$record->latitude, $record->longitude]);
        }
    }

    /** @param string $source Trusted checkout. @param string $name Method. @return string Original method. */
    private function sourceMethod(string $source, string $name): string
    {
        if (!preg_match('/    protected function ' . $name . '\(.*?^    }/ms', $source, $match)) {
            throw new RuntimeException('Missing production method: ' . $name);
        }
        return $match[0];
    }
}

/** Application/container boundaries only; prepare methods are read from the checkout. */
final class VersionIncrementTestFactory
{
    /** @return object Input fixture for event preparation. */
    public static function getApplication(): object
    {
        $input = new class {
            /** @param string $key Field. @param mixed $default Fallback. @param string $filter Filter. @return mixed */
            public function get($key, $default = null, $filter = '')
            {
                return ['starthours' => '10', 'startminutes' => '30', 'endhours' => '12', 'endminutes' => '00'][$key] ?? $default;
            }
        };

        return new class ($input) {
            public function __construct(public object $input) {}

            public function isClient(string $client): bool
            {
                return $client === 'site';
            }
        };
    }

    /** @return object Unused database lookup boundary. */
    public static function getContainer(): object
    {
        return new class {
            /** @param string $name Service. @return object No database is accessed. */
            public function get($name): object
            {
                return new stdClass();
            }
        };
    }
}
