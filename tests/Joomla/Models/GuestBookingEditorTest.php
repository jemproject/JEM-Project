<?php
declare(strict_types=1);

use Joomla\CMS\Form\Form;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Verify the two Joomla forms and the policy used when the frontend writes event attributes. */
final class GuestBookingEditorTest extends JoomlaTestCase
{
    protected function setUp(): void
    {
        self::bootJoomlaSite();
        require_once JEM_TEST_ROOT . '/site/classes/guestbookingsettings.class.php';
    }

    /** @return void Saved modes render identically and survive a Joomla form POST from either editor. */
    public function testFormRoundTrip(): void
    {
        foreach (['site', 'admin'] as $client) {
            $form = new Form('guest.' . $client, ['control' => 'jform']);
            self::assertTrue($form->loadFile(JEM_TEST_ROOT . '/' . $client . '/models/forms/event.xml'));
            $field = $form->getField('guest_booking', 'attribs');
            self::assertSame(['0', '1', '2'], array_column($field->options, 'value'));
            self::assertSame('0', (string) $field->value);
            foreach (['1', '2', '0'] as $mode) {
                $submitted = ['attribs' => ['guest_booking' => $mode]];
                $form->bind($submitted);
                self::assertSame($mode, (string) $form->getField('guest_booking', 'attribs')->value);
                self::assertSame($mode, $form->filter($submitted)['attribs']['guest_booking']);
                self::assertTrue($field->validate($mode, 'attribs'));
            }
            self::assertInstanceOf(RuntimeException::class, $field->validate('9', 'attribs'));
            self::assertSame($client === 'admin', $form->getField('guest_booking_ip_limit', 'attribs') !== false);
        }
    }

    /** @return void Creation, ownership and delegated management complement the normal event editing ACL. */
    public function testEditorPermissions(): void
    {
        $actor = new class {
            public int $id = 7;
            public bool $block = false;
            public array $actions = [];
            public function authorise(string $action, string $asset): bool
            {
                return $asset === 'com_jem' && in_array($action, $this->actions, true);
            }
        };
        $event = (object) ['id' => 15, 'created_by' => 9];
        self::assertFalse(JemGuestBookingSettings::canConfigure($actor, $event));
        self::assertTrue(JemGuestBookingSettings::canConfigure($actor, null));
        foreach (['core.manage', 'core.admin', 'jem.attendees.manage'] as $action) {
            $actor->actions = [$action];
            self::assertTrue(JemGuestBookingSettings::canConfigure($actor, $event));
        }
        $actor->actions = [];
        $event->created_by = 7;
        self::assertTrue(JemGuestBookingSettings::canConfigure($actor, $event));
        $actor->block = true;
        self::assertFalse(JemGuestBookingSettings::canConfigure($actor, $event));
        $actor->block = false;
        $actor->id = 0;
        self::assertFalse(JemGuestBookingSettings::canConfigure($actor, null));
    }

    /** @return void An edit keeps the backend quota and preserves the mode when omitted or protected. */
    public function testSettingsSurvivePartialAndUnauthorisedEdits(): void
    {
        $old = (object) ['attribs' => '{"guest_booking":2,"guest_booking_ip_limit":37}'];
        $input = ['other' => 1, 'guest_booking' => '0', 'guest_booking_ip_limit' => 900];
        $expected = ['other' => 1, 'guest_booking' => 2, 'guest_booking_ip_limit' => 37];
        self::assertEquals($expected, JemGuestBookingSettings::frontendAttributes($input, $old, false));
        self::assertEquals($expected, JemGuestBookingSettings::frontendAttributes(['other' => 1], $old, true));
        $expected['guest_booking'] = 0;
        self::assertEquals($expected, JemGuestBookingSettings::frontendAttributes($input, $old, true));
        self::assertSame(['other' => 1], JemGuestBookingSettings::frontendAttributes($input, null, false));
        self::assertSame(['other' => 1, 'guest_booking' => 0], JemGuestBookingSettings::frontendAttributes($input, null, true));
        $this->expectException(InvalidArgumentException::class);
        JemGuestBookingSettings::frontendAttributes(['guest_booking' => '2x'], $old, true);
    }
}
