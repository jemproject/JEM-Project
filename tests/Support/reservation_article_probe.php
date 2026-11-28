<?php

declare(strict_types=1);

// Reuse the real article-policy SQL fixture; never bootstrap or write to the installed site.
ob_start();
require $argv[1] . '/tests/Support/notification_article_probe.php';
ob_end_clean();
require JEM_TEST_ROOT . '/site/classes/registrationidentity.class.php';
require JEM_TEST_ROOT . '/site/classes/ticketpolicy.class.php';
foreach (['dates TEXT', 'times TEXT', 'published INTEGER', 'event_status TEXT', 'locid INTEGER', 'venue_snapshot TEXT', 'image_path TEXT', 'online_meeting_url TEXT'] as $column) {
    $db->setQuery('ALTER TABLE qa_jem_events ADD COLUMN ' . $column)->execute();
}
$db->setQuery("UPDATE qa_jem_events SET dates='2026-12-15', times='19:00:00', published=1, event_status='scheduled', locid=0")->execute();
$db->setQuery('CREATE TABLE qa_users (id INTEGER, name TEXT, email TEXT, block INTEGER)')->execute();
$db->setQuery("INSERT INTO qa_users VALUES (17, 'Fixture', 'fixture@example.invalid', 0)")->execute();
$db->setQuery('CREATE TABLE qa_jem_register (id INTEGER, event INTEGER, uid INTEGER, reference TEXT, status INTEGER, waiting INTEGER, invitation_key TEXT, payment_state TEXT, pricing_mode TEXT, places INTEGER, revision INTEGER, currency TEXT, grand_total TEXT, guest_email TEXT, guest_name TEXT)')->execute();
$row = (object) ['id' => 7, 'event' => 1, 'uid' => 17, 'reference' => JemRegistrationIdentity::generateRegistrationReference(),
    'status' => 1, 'waiting' => 0, 'invitation_key' => 'fixture-only', 'payment_state' => 'free', 'pricing_mode' => 'classic',
    'places' => 2, 'revision' => 1, 'currency' => 'EUR', 'grand_total' => '0.00', 'guest_email' => '', 'guest_name' => ''];
$db->insertObject('#__jem_register', $row);
$notificationSource = file_get_contents(JEM_TEST_ROOT . '/site/classes/notificationservice.class.php');
eval('class ReservationTitleProbe { public function __construct(private object $db) {}'
    . articleMailMethod($notificationSource, 'getOwnedRegistration') . '}');

/** Payment/seat collaborators are fixed; reader SQL and title methods are production code. */
class TicketTitleProbeBoundary
{
    /** @param object $db Isolated SQLite database. */
    public function __construct(protected object $db) {}
    /** @return array One authorised fixture category. */
    protected function categories($id): array { return [1]; }
    /** @return bool Controlled operator permission. */
    protected static function can(...$args): bool { return true; }
    /** @return array No payment or admissions in this fixture. */
    protected function ledger($reference): array { return ['paid' => 0, 'entered' => 0, 'currency' => '', 'pools' => [], 'seats' => [], 'last' => 0, 'history' => []]; }
    /** @return array General admission without area pools. */
    protected function pools($row): array { return []; }
    /** @return array No numbered seats. */
    protected function seatReferences($event, $row): array { return []; }
}
$ticketSource = file_get_contents(JEM_TEST_ROOT . '/site/classes/ticketservice.class.php');
$methods = '';
foreach (['load', 'snapshot', 'lookup', 'document', 'invitationDocument'] as $name) {
    $methods .= articleMailMethod($ticketSource, $name);
}
eval('class TicketTitleProbe extends TicketTitleProbeBoundary {' . $methods . '}');
$service = new TicketTitleProbe($db);
$user = (object) ['id' => 17];
$language = $case['document_language'] ?? '';
$event = $db->setQuery('SELECT * FROM #__jem_events WHERE id=1')->loadObject();
$before = clone $event;
$title = JemHelper::getEventDisplayTitle($event, $language, 17);
$details = (new ReservationTitleProbe($db))->getOwnedRegistration(7, 17);
$document = $service->document($row->reference, 1, $user, $language);
$lookup = $service->lookup($row->reference, 1, $user);
$invited = clone $row;
if (!empty($case['guest'])) {
    $invited->uid = 0;
    $invited->guest_email = 'guest@example.invalid';
    $invited->guest_name = 'Guest';
}
$invitation = $service->invitationDocument($invited, $language);

// Execute the authorised event-reading block of the invitation view, not its token/session bootstrap.
$view = file_get_contents(JEM_TEST_ROOT . '/site/views/invitation/view.html.php');
preg_match('/                \$event = \$db->setQuery\(\'SELECT id,title,.*?\n                }/s', $view, $block);
if (!$block) {
    throw new RuntimeException('Invitation reader not found');
}
eval('class InvitationTitleProbe { public array $invitationRows = []; public function display($db, $row) {' . $block[0] . '}}');
$invitationView = new InvitationTitleProbe();
$invitationView->display($db, $invited);

$layouts = [];
foreach (['order', 'admission'] as $kind) {
    $displayData = ['ticket' => $document, 'entry' => null, 'number' => 1, 'count' => 1,
        'translate' => static fn ($key) => $key, 'image' => '', 'pdf' => new stdClass()];
    ob_start();
    require JEM_TEST_ROOT . '/site/layouts/tickets/' . $kind . '/default.php';
    $layouts[$kind] = ob_get_clean();
}

echo json_encode([
    'title' => $title, 'unchanged' => $before == $event, 'details' => $details->event_title,
    'owner_pdf' => $document['event'], 'lookup' => $lookup['event'], 'invitation_pdf' => $invitation['event'],
    'invitation_view' => $invitationView->invitationRows[0]['event']->title, 'layouts' => $layouts,
    'native_stored' => $db->setQuery('SELECT title FROM #__jem_events WHERE id=1')->loadResult(),
    'same_reference' => $document['reference'] === $row->reference && $invitation['reference'] === $row->reference,
    'same_quantities' => $document['places'] === 2 && $invitation['places'] === 2,
    'missing_owner' => (new ReservationTitleProbe($db))->getOwnedRegistration(7, 999) === null,
], JSON_THROW_ON_ERROR);
