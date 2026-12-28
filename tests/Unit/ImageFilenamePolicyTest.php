<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/imagefilenamepolicy.class.php';

final class ImageFilenamePolicyTest extends TestCase
{
    public function testUniqueModeRemainsTheDefault(): void
    {
        self::assertSame(JemImageFilenamePolicy::UNIQUE, JemImageFilenamePolicy::mode((object) array()));
        self::assertSame(
            JemImageFilenamePolicy::ORIGINAL,
            JemImageFilenamePolicy::mode((object) array('image_filename_policy' => 'original'))
        );
    }

    public function testEventPolicyIsScopedToDirectEventUploads(): void
    {
        $settings = (object) ['image_filename_policy' => 'event'];
        self::assertSame('event', JemImageFilenamePolicy::mode($settings, 'event'));
        foreach (['venue', 'category', ''] as $resource) {
            self::assertSame('unique', JemImageFilenamePolicy::mode($settings, $resource));
        }
    }

    public function testEventNamesUseAnOptionalDateAndIndependentRoles(): void
    {
        $event = ['title' => 'San Silvestre Complutense', 'dates' => '2026-12-31'];
        self::assertSame('20261231-san-silvestre-complutense-intro', JemImageFilenamePolicy::eventStem($event, 'userfile'));
        self::assertSame('20261231-san-silvestre-complutense-full', JemImageFilenamePolicy::eventStem($event, 'fulluserfile'));
        $event['dates'] = '';
        self::assertSame('san-silvestre-complutense-full', JemImageFilenamePolicy::eventStem($event, 'fulluserfile'));
        self::assertSame('event-intro', JemImageFilenamePolicy::eventStem(['dates' => '2027-02-29'], 'userfile'));
    }

    public function testLongNamesLeaveSpaceForTheUniqueSuffixAndExtension(): void
    {
        $event = ['title' => str_repeat('Race ', 100), 'dates' => '2028-02-29'];
        $stem = JemImageFilenamePolicy::eventStem($event, 'userfile');
        self::assertStringStartsWith('20280229-race-', $stem);
        self::assertStringEndsWith('-intro', $stem);
        self::assertLessThanOrEqual(100, strlen($stem . '_0123456789abcdef.webp'));
    }

    public function testOriginalNameIsSanitisedAndRetainsItsExtension(): void
    {
        self::assertSame('foto_prueba.jpg', JemImageFilenamePolicy::originalName('Foto Prueba.JPG'));
        self::assertSame('renamed_image.png', JemImageFilenamePolicy::originalName('archive.png', 'Renamed image'));
        self::assertSame('photo.webp', JemImageFilenamePolicy::originalName('folder\\Photo.WEBP'));
    }

    public function testOriginalNameFitsImageColumn(): void
    {
        self::assertLessThanOrEqual(100, strlen(JemImageFilenamePolicy::originalName(str_repeat('x', 130) . '.jpg')));
    }
}
