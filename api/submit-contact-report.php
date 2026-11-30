<?php
/**
 * =====================================================================
 * Submit Contact Report (api/submit-contact-report.php)
 * ---------------------------------------------------------------------
 * Called by assets/js/chatbot-widget.js when a visitor submits the
 * "Contact NSHC Directly" modal's message (includes/shared/
 * chatbot_widget.php) — previously just a mailto: link, which silently
 * did nothing on a device with no email app configured and never
 * actually confirmed delivery. This sends the message for real, over
 * SMTP (includes/shared/mailer.php's hc_send_email() — the same real
 * mailer api/register.php/approve-account.php/reject-account.php
 * already use), straight to the office's own real contactEmail
 * (includes/shared/homepage_settings.php's hc_get_homepage_settings()
 * — never a hardcoded address, so this can never drift out of sync
 * with what a sub-admin has actually set on subadmin/homepage_settings.php).
 *
 * Also logged to a new "contact_reports" Firestore collection —
 * durable even if the SMTP send happens to fail (hc_send_email()
 * never throws; its boolean result is recorded on the doc so staff
 * reviewing this collection directly can tell a delivered report from
 * one that needs a manual follow-up).
 * =====================================================================
 */

require_once __DIR__ . '/../config/firebase.php';
require_once __DIR__ . '/../includes/shared/homepage_settings.php'; // hc_get_homepage_settings()
require_once __DIR__ . '/../includes/shared/mailer.php'; // hc_send_email(), hc_account_email_shell()

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];

$message = trim((string) ($body['message'] ?? ''));
$replyEmail = trim((string) ($body['replyEmail'] ?? ''));

if ($message === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please type your message before sending.']);
    exit;
}
$message = mb_substr($message, 0, 2000);

if ($replyEmail !== '' && filter_var($replyEmail, FILTER_VALIDATE_EMAIL) === false) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please enter a valid email address, or leave it blank.']);
    exit;
}

$settings = hc_get_homepage_settings();
$officeEmail = trim((string) ($settings['contactEmail'] ?? ''));
if ($officeEmail === '' || filter_var($officeEmail, FILTER_VALIDATE_EMAIL) === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'This office has no contact email configured yet. Please call us instead.']);
    exit;
}

$bodyHtml = '<p style="margin:0 0 12px; font-size:14px; line-height:1.6;">A visitor sent this message through the HEALTrack homepage chatbot\'s "Contact NSHC Directly" form:</p>'
    . '<p style="margin:0 0 16px; font-size:14px; line-height:1.6; background:#f3f4f6; border-radius:8px; padding:12px 14px; white-space:pre-wrap;">' . nl2br(htmlspecialchars($message)) . '</p>'
    . ($replyEmail !== ''
        ? '<p style="margin:0; font-size:14px; line-height:1.6;">Reply to: <a href="mailto:' . htmlspecialchars($replyEmail) . '">' . htmlspecialchars($replyEmail) . '</a></p>'
        : '<p style="margin:0; font-size:13px; line-height:1.6; color:#7A7478;">The visitor did not leave a reply email address.</p>');

$sent = hc_send_email($officeEmail, 'North Super Health Center', 'New message from the HEALTrack website', hc_account_email_shell('New message from the website', $bodyHtml));

$firestore->addDocument('contact_reports', [
    'message' => $message,
    'replyEmail' => $replyEmail !== '' ? $replyEmail : null,
    'officeEmail' => $officeEmail,
    'emailSent' => $sent,
    'submittedAt' => date('c'),
]);

if (!$sent) {
    // Still a 200 — the report is saved either way — but the client
    // shows a softer "we have it, but delivery is unconfirmed" message
    // instead of claiming the office definitely received it.
    echo json_encode(['success' => true, 'delivered' => false]);
    exit;
}

echo json_encode(['success' => true, 'delivered' => true]);
