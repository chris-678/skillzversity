<?php
// Aegis synthetic test suite. Runs against a temp state dir; touches no
// production data. Usage: AEGIS_STATE_DIR=/tmp/aegis-test php tests/run.php
declare(strict_types=1);
if (!getenv('AEGIS_STATE_DIR')) putenv('AEGIS_STATE_DIR=/tmp/aegis-test-' . getmypid());
require_once dirname(__DIR__) . '/core/aegis-lib.php';
aegis_ensure_state();

$pass = 0; $fail = 0;
function check(string $name, bool $cond, string $extra = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS {$name}\n"; }
    else { $fail++; echo "FAIL {$name} {$extra}\n"; }
}

// Spam patterns from Dec 29 must score reject/quarantine
foreach ([
    ['casino_777seo', 'x@gmail.com', '', ''],
    ['astrologiy_pro', 'x@gmail.com', '', ''],
    ['fizicheskaya_ohrana', 'x@gmail.com', '', ''],
    ['xKqzvLmPwR', 'a@a.com', '', ''],
    ['johnsmith', 'a@a.com', 'John', 'Smith'],
    ['tempuser', 'x@mailinator.com', 'Temp', 'User'],
    ['generatedname', 'x@gmail.com', 'Generatedname Generatedname', 'Generatedname'],
] as [$u, $e, $f, $l]) {
    $v = aegis_spam_score($u, $e, $f, $l);
    check("spam rejected/quarantined: {$u}/{$e}", $v['score'] >= 45, 'score=' . $v['score']);
}
// Legitimate Nigerian/Canadian names must pass clean
foreach ([
    ['adewale.ogunleye', 'adewale@gmail.com', 'Adewale', 'Ogunleye'],
    ['chiamaka.nwosu', 'chiamaka.nwosu@yahoo.com', 'Chiamaka', 'Nwosu'],
    ['jeanfrancois.tremblay', 'jf.tremblay@outlook.com', 'Jean-Francois', 'Tremblay'],
    ['maryjane.oconnor', 'mj.oconnor@gmail.com', 'Mary-Jane', "O'Connor"],
    ['izuchukwu.ogbuju', 'izuchrisa@gmail.com', 'Izuchukwu', 'Ogbuju'],
    ['ngozi.eze', 'ngozi.eze@gmail.com', 'Ngozi', 'Eze'],
    ['sarah.macdonald', 'sarah.macdonald@icloud.com', 'Sarah', 'MacDonald'],
    ['oluwaseun.adebayo', 'seun.adebayo@gmail.com', 'Oluwaseun', 'Adebayo'],
] as [$u, $e, $f, $l]) {
    $v = aegis_spam_score($u, $e, $f, $l);
    check("legit passes: {$f} {$l}", $v['score'] < 45, 'score=' . $v['score'] . ' ' . implode(';', $v['reasons']));
}

// Payload scan
check('sqli detected', aegis_payload_scan('1 UNION SELECT password FROM users')[0]['rule'] === 'sqli');
check('xss detected', aegis_payload_scan('"><script>alert(1)</script>')[0]['rule'] !== null);
check('traversal detected', count(aegis_payload_scan('../../etc/passwd')) >= 1);
check('clean text passes', aegis_payload_scan('Excel pivot tables for beginners') === []);
check('webhook allowlisted', aegis_path_allowlisted('/wp-json/wc/v3/orders') && aegis_path_allowlisted('/?wc-api=WC_Gateway_Paystack'));
check('career action allowlisted', aegis_career_action('sv_resume_builder_generate'));

// Upload script check
check('php upload blocked', aegis_upload_script_check('shell.php') !== null);
check('double ext blocked', aegis_upload_script_check('shell.php.jpg') !== null);
check('jpg allowed', aegis_upload_script_check('photo.jpg') === null);
check('pdf allowed', aegis_upload_script_check('cv.pdf') === null);

// Cloudflare real IP: header trusted only from CF peer
check('cf header trusted from cf peer',
    aegis_real_ip(['REMOTE_ADDR' => '104.16.1.1', 'HTTP_CF_CONNECTING_IP' => '41.58.1.2']) === '41.58.1.2');
check('cf header spoof rejected',
    aegis_real_ip(['REMOTE_ADDR' => '41.58.9.9', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4']) === '41.58.9.9');
check('refuse block cloudflare ip', aegis_block_ip('104.16.1.1', 60, 'test')['ok'] === false);

// Rate limit
$allowed = 0;
for ($i = 0; $i < 7; $i++) { [$ok] = aegis_rate_hit('test', '1.2.3.4', 5, 60); if ($ok) $allowed++; }
check('rate limit allows 5 then blocks', $allowed === 5, "allowed={$allowed}");

// Login lockout progressive + owner per-IP only + unblock
for ($i = 0; $i < 5; $i++) $r = aegis_login_failure('izuchrisa@gmail.com', '41.58.1.2', 'fp1', true);
check('admin account locks after 5 fails from one IP', !empty($r['locked']));
check('lock caps admin at 15 min', ($r['retry_after'] ?? 0) <= 900);
check('owner from another IP not locked',
    aegis_login_lock_check('izuchrisa@gmail.com', '99.99.99.99', 'fp2') === null);
check('locked ip is locked', aegis_login_lock_check('izuchrisa@gmail.com', '41.58.1.2', 'fp1') !== null);
aegis_unblock('izuchrisa@gmail.com');
check('one-tap unblock clears', aegis_login_lock_check('izuchrisa@gmail.com', '41.58.1.2', 'fp1') === null);
// Credential stuffing across accounts from one IP
for ($i = 0; $i < 25; $i++) $r = aegis_login_failure('user' . $i, '41.58.7.7', 'fpX', false);
check('ip aggregate stuffing locks', aegis_login_lock_check('anyone', '41.58.7.7', 'other') !== null);

// Approvals: typed, idempotent, atomic claim, expiry
check('untyped action refused', aegis_approval_create('rm_rf_everything', [], 'x') === null);
$a1 = aegis_approval_create('block_ip_temp', ['ip' => '41.58.3.3', 'minutes' => 60], 'test');
$a2 = aegis_approval_create('block_ip_temp', ['ip' => '41.58.3.3', 'minutes' => 60], 'test again');
check('approval idempotent', $a1['id'] === $a2['id']);
check('claim once', aegis_approval_claim($a1['id'], 'chris') !== null);
check('second claim refused', aegis_approval_claim($a1['id'], 'chris') === null);
aegis_approval_finish($a1['id'], 'done', ['result' => 'test']);

// Audit hash chain
aegis_audit('test.event', ['n' => 1]);
$v = aegis_audit_verify();
check('audit chain intact', $v['ok'] && $v['entries'] >= 3, json_encode($v));

// Incident dedupe
$i1 = aegis_incident('high', 'test', 'Test incident', 'detail', 'test-fp', []);
$i2 = aegis_incident('high', 'test', 'Test incident', 'detail', 'test-fp', []);
check('incident deduped with count', $i1['id'] === $i2['id'] && $i2['count'] === 2);

// Plain text + severity
check('plain strips asterisks', !str_contains(aegis_plain('**bold** and *star*'), '*'));
check('security changelog high', aegis_changelog_severity('Fixed XSS vulnerability')['severity'] === 'high');
check('empty changelog unverified', aegis_changelog_severity('')['verified'] === false);

// Kill switch config round-trip
$cfg = aegis_config(); $cfg['mode'] = 'paused'; aegis_config_save($cfg);
check('kill switch paused persists', aegis_config()['mode'] === 'paused');
$cfg['mode'] = 'active'; aegis_config_save($cfg);
check('kill switch active persists', aegis_config()['mode'] === 'active');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
