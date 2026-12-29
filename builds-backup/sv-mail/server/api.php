<?php
declare(strict_types=1);
// SV Mail native app bridge (Chris order 2026-12-28). Isolated in /mail-app/.
// Auth: WP admin session issued by Google sign-in (allowlist izuchrisa@gmail.com).
// Reuses existing svmail IMAP/SMTP library outside webroot. Main site untouched.
require_once dirname(__DIR__) . "/wp-load.php";
header("X-Robots-Tag: noindex, nofollow");
header("Cache-Control: no-store");
$libDir = "/home/elajremo/svmail/lib";
$dataDir = "/home/elajremo/svmail-data";
require $libDir . "/Store.php";
require $libDir . "/ImapClient.php";
require $libDir . "/MimeParser.php";
require $libDir . "/SmtpClient.php";
require $libDir . "/Sanitizer.php";
$store = new Store($dataDir);
function jsonOut(array $d, int $c = 200): void { http_response_code($c); header("Content-Type: application/json; charset=utf-8"); echo json_encode($d); exit; }
function fail(string $m, int $c = 400): void { jsonOut(["error" => $m], $c); }
function bodyJson(): array { $d = json_decode((string) file_get_contents("php://input"), true); return is_array($d) ? $d : []; }
if (!is_user_logged_in() || !current_user_can("manage_options") ||
    strtolower((string) wp_get_current_user()->user_email) !== "izuchrisa@gmail.com") {
    fail("login_required", 403);
}
function imapFor(Store $store, string $mailbox): ImapClient {
    $cred = $store->getMailboxCred($mailbox);
    if (!$cred) fail("Mailbox $mailbox is not connected yet.", 400);
    $imap = new ImapClient(); $imap->connect(); $imap->login($cred["loginUser"], $cred["password"]);
    return $imap;
}
function isNoise(array $m): bool {
    $from = strtolower($m["from"]["email"] ?? ""); $subj = strtolower($m["subject"] ?? "");
    if (in_array($m["mailbox"] ?? "", ["postmaster", "bounces"], true)) return true;
    foreach (["dmarc", "lfd on", "csf", "report domain:", "delivery status notification", "undelivered mail", "mail delivery failed", "placement test", "warmup"] as $n)
        if (str_contains($subj, $n) || str_contains($from, $n)) return true;
    return false;
}
/** Find a special folder (Sent/Trash/Drafts/Archive/Junk) from LIST output. */
function specialFolder(array $folders, string $kind): ?string
{
    $flagMap = ['sent' => '\\Sent', 'trash' => '\\Trash', 'drafts' => '\\Drafts', 'archive' => '\\Archive', 'junk' => '\\Junk'];
    $nameMap = ['sent' => ['sent'], 'trash' => ['trash', 'deleted'], 'drafts' => ['draft'], 'archive' => ['archive'], 'junk' => ['junk', 'spam']];
    foreach ($folders as $f) {
        if (in_array($flagMap[$kind], $f['flags'], true)) return $f['name'];
    }
    foreach ($folders as $f) {
        $lower = strtolower($f['name']);
        foreach ($nameMap[$kind] as $needle) {
            if (str_contains($lower, $needle)) return $f['name'];
        }
    }
    return null;
}

function folderDisplay(string $name): string
{
    if (strtoupper($name) === 'INBOX') return 'Inbox';
    $parts = explode('.', $name);
    return end($parts) ?: $name;
}

function envelopeAddress($addrList): array
{
    if (!is_array($addrList) || !$addrList) return ['name' => '', 'email' => ''];
    $first = $addrList[0];
    if (!is_array($first)) return ['name' => '', 'email' => ''];
    $name = MimeParser::decodeHeader((string) ($first[0] ?? ''));
    $mailbox = (string) ($first[2] ?? '');
    $host = (string) ($first[3] ?? '');
    $email = $host !== '' ? $mailbox . '@' . $host : $mailbox;
    return ['name' => $name, 'email' => $email];
}

function envelopeAddressList($addrList): array
{
    if (!is_array($addrList)) return [];
    $out = [];
    foreach ($addrList as $a) {
        if (!is_array($a)) continue;
        $name = MimeParser::decodeHeader((string) ($a[0] ?? ''));
        $mailbox = (string) ($a[2] ?? '');
        $host = (string) ($a[3] ?? '');
        $email = $host !== '' ? $mailbox . '@' . $host : $mailbox;
        if ($email !== '') $out[] = ['name' => $name, 'email' => $email];
    }
    return $out;
}

function structureHasAttachments($node): bool
{
    if (is_string($node)) return strcasecmp($node, 'attachment') === 0;
    if (is_array($node)) {
        foreach ($node as $v) {
            if (structureHasAttachments($v)) return true;
        }
    }
    return false;
}

/** Turn a raw first-part snippet into a short plain-text preview line. */
function snippetText(string $raw): string
{
    $s = trim($raw);
    if ($s === '') return '';
    // base64-encoded part?
    if (preg_match('/^[A-Za-z0-9+\/=\s]{40,}$/', $s)) {
        $decoded = base64_decode(preg_replace('/\s+/', '', $s) ?? '', true);
        if ($decoded !== false && preg_match('/^[\x09\x0a\x0d\x20-\x7e\xc2-\xf4]/', $decoded)) $s = $decoded;
    }
    if (str_contains($s, '=')) {
        $qp = quoted_printable_decode($s);
        if ($qp !== '' && mb_check_encoding($qp, 'UTF-8')) $s = $qp;
    }
    if (str_contains($s, '<')) {
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    }
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    $s = trim($s);
    // Binary/encoded parts (e.g. DMARC gzip reports) make useless previews.
    $len = mb_strlen($s, 'UTF-8');
    if ($len > 0) {
        $readable = preg_match_all('/[\p{L}\p{N} .,!?;:\'"@#%&()\-–—\/]/u', $s);
        if ($readable === false || $readable / $len < 0.6) return '';
        if (preg_match('/[A-Za-z0-9+\/]{60,}={0,2}/', $s)) return '';
    }
    return $len > 90 ? mb_substr($s, 0, 90, 'UTF-8') . '…' : $s;
}

function summarize(string $mailbox, string $folder, array $fetch, string $snippet = '', bool $system = false, bool $reconstructed = false): array
{
    $env = $fetch['ENVELOPE'] ?? [];
    $flags = $fetch['FLAGS'] ?? [];
    $flags = is_array($flags) ? array_map(static fn($f) => strtolower((string) $f), $flags) : [];
    $dateStr = (string) ($fetch['INTERNALDATE'] ?? ($env[0] ?? ''));
    $ts = strtotime($dateStr) ?: 0;
    return [
        'mailbox' => $mailbox,
        'folder' => $folder,
        'uid' => (int) ($fetch['UID'] ?? 0),
        'from' => envelopeAddress($env[2] ?? null),
        'to' => envelopeAddressList($env[5] ?? null),
        'subject' => MimeParser::decodeHeader((string) ($env[1] ?? '')) ?: '(no subject)',
        'snippet' => $snippet,
        'date' => $ts ? gmdate('c', $ts) : null,
        'timestamp' => $ts,
        'seen' => in_array('\\seen', $flags, true),
        'flagged' => in_array('\\flagged', $flags, true),
        'answered' => in_array('\\answered', $flags, true),
        'hasAttachments' => structureHasAttachments($fetch['BODYSTRUCTURE'] ?? null),
        'size' => (int) ($fetch['RFC822.SIZE'] ?? 0),
        'messageId' => (string) ($env[9] ?? ''),
        'system' => $system,
        'reconstructed' => $reconstructed,
    ];
}

/** Transparent heuristic spam-risk check for compose (Chris 2026-12-28).
 *  No existing compose scorer on server; placement/verdict jobs measure after
 *  sending. This estimates risk before sending. Score 0-100, higher = riskier. */
function spamCheck(string $subject, string $body, string $to): array
{
    $score = 0; $reasons = [];
    $subj = trim($subject); $text = trim($body);
    $all = mb_strtolower($subj . "\n" . $text);
    $add = static function (int $pts, string $why) use (&$score, &$reasons): void {
        $score += $pts; $reasons[] = $why;
    };
    if ($subj === "") $add(15, "No subject");
    if (mb_strlen($subj) > 90) $add(8, "Very long subject");
    $letters = preg_replace('/[^A-Za-z]/', '', $subj) ?? '';
    if (strlen($letters) >= 8 && preg_match_all('/[A-Z]/', $letters) / strlen($letters) > 0.6)
        $add(18, "Subject mostly ALL CAPS");
    if (substr_count($subj, '!') >= 2) $add(10, "Multiple exclamation marks in subject");
    if (preg_match('/(\$\$|££|€€|!!!|\?\?\?|\*\*\*)/', $subj . $text))
        $add(10, "Repeated money/punctuation symbols");
    $phrases = [
        'free money' => 20, 'you won' => 20, 'winner' => 14, 'claim now' => 16,
        'act now' => 14, 'limited time' => 10, 'urgent' => 8, 'click here' => 14,
        'guaranteed' => 10, 'risk-free' => 12, 'no obligation' => 10,
        'earn money' => 16, 'make money fast' => 20, 'crypto' => 8,
        'investment opportunity' => 14, 'double your' => 16, '100% free' => 16,
        'buy now' => 10, 'order now' => 10, 'special promotion' => 8,
        'dear friend' => 10, 'dear sir/madam' => 12, 'kindly' => 6,
        'wire transfer' => 16, 'gift card' => 14, 'password' => 8,
        'verify your account' => 16, 'account suspended' => 16,
    ];
    $hits = [];
    foreach ($phrases as $phrase => $pts)
        if (str_contains($all, $phrase)) { $score += $pts; $hits[] = $phrase; }
    if ($hits) $reasons[] = "Spam phrases: " . implode(", ", array_slice($hits, 0, 4));
    $links = preg_match_all('#https?://[^\s<]+#i', $text);
    if ($links >= 5) $add(16, "$links links in body");
    elseif ($links >= 3) $add(8, "$links links in body");
    if (preg_match('#https?://(bit\.ly|tinyurl\.com|t\.co|goo\.gl|rb\.gy)/#i', $text))
        $add(16, "Shortened link (filters distrust these)");
    $words = preg_split('/\s+/', $text) ?: [];
    $capsWords = 0;
    foreach ($words as $w) if (preg_match('/^[A-Z]{4,}$/', trim($w, ".,!?"))) $capsWords++;
    if ($capsWords >= 4) $add(12, "$capsWords ALL-CAPS words");
    if (mb_strlen($text) < 40 && $links >= 1) $add(14, "Very short body with a link");
    if (substr_count($text, '!') >= 5) $add(8, "Many exclamation marks");
    $recipients = count(array_filter(preg_split('/[,\s]+/', trim($to)) ?: []));
    if ($recipients >= 10) $add(12, "$recipients recipients");
    elseif ($recipients >= 5) $add(6, "$recipients recipients");
    if (!preg_match('/\b(hi|hello|dear|good (morning|afternoon|evening))\b/i', $text)
        && mb_strlen($text) > 0 && !str_contains($text, '--- '))
        $add(5, "No greeting/personal opening");
    $score = max(0, min(100, $score));
    $verdict = $score >= 50 ? "spam_risk" : ($score >= 25 ? "caution" : "inbox_likely");
    return ["score" => $score, "verdict" => $verdict, "reasons" => $reasons,
        "note" => "Heuristic estimate before sending, not a guarantee."];
}

// ---------- API ----------
$api = (string) ($_GET["api"] ?? "status");
try {
    switch ($api) {
        case "status":
        case "signatures":
            // Exact per-mailbox signature the server adds at send time, so the
            // app can show it in compose (Chris 2026-12-28). Single source:
            // "Warm regards,\n" . Store::signoff($mailbox).
            $signatures = [];
            foreach (Store::MAILBOXES as $mb)
                $signatures[$mb] = "Warm regards,\n" . Store::signoff($mb);
            jsonOut(["ok" => true, "email" => wp_get_current_user()->user_email,
                "configured" => $store->configuredMailboxes(), "allMailboxes" => Store::MAILBOXES,
                "defaultFive" => Store::DEFAULT_FIVE, "activeAccount" => $store->getActiveAccount(),
                "signatures" => $signatures]);
        case "mailboxes":
            $configured = $store->configuredMailboxes(); $counts = [];
            foreach ($configured as $mb) {
                try { $imap = imapFor($store, $mb); $counts[$mb] = $imap->status("INBOX"); $imap->logout(); }
                catch (Throwable $e) { $counts[$mb] = ["messages" => 0, "unseen" => 0, "error" => $e->getMessage()]; }
            }
            jsonOut(["configured" => $configured, "counts" => $counts]);
        case "folders":
            $mb = (string) ($_GET["mailbox"] ?? "");
            if (!in_array($mb, Store::MAILBOXES, true)) fail("Unknown mailbox");
            $imap = imapFor($store, $mb); $out = [];
            foreach ($imap->listFolders() as $f) {
                if (in_array("\\Noselect", $f["flags"], true)) continue;
                $out[] = ["name" => $f["name"], "display" => folderDisplay($f["name"])];
            }
            $imap->logout(); jsonOut(["folders" => $out]);
        case "list":
            $requested = array_values(array_filter(array_map("trim", explode(",", (string) ($_GET["mailboxes"] ?? "")))));
            $configured = $store->configuredMailboxes();
            $mailboxes = $requested ? array_values(array_intersect($requested, $configured))
                : array_values(array_intersect(Store::DEFAULT_FIVE, $configured));
            if (!$mailboxes) $mailboxes = $configured;
            $folder = (string) ($_GET["folder"] ?? "INBOX");
            $folderKind = in_array(strtolower($folder), ["sent","drafts","trash","junk","archive"], true) ? strtolower($folder) : null;
            $kindFallback = ["sent"=>"INBOX.Sent","drafts"=>"INBOX.Drafts","trash"=>"INBOX.Trash","junk"=>"INBOX.Junk","archive"=>"INBOX.Archive"];
            $limit = max(1, min(100, (int) ($_GET["limit"] ?? 40)));
            $offset = max(0, (int) ($_GET["offset"] ?? 0));
            $q = trim((string) ($_GET["q"] ?? ""));
            $relevantOnly = ($_GET["relevant"] ?? "1") !== "0";
            $messages = []; $totals = [];
            foreach ($mailboxes as $mb) {
                try {
                    $imap = imapFor($store, $mb);
                    $mbFolder = $folderKind !== null
                        ? (specialFolder($imap->listFolders(), $folderKind) ?? $kindFallback[$folderKind]) : $folder;
                    $imap->select($mbFolder);
                    $criteria = $q !== "" ? 'TEXT "' . str_replace(["\\",'"'], ["\\\\",'\\"'], $q) . '"' : "ALL";
                    $uids = $imap->uidSearch($criteria);
                    $totals[$mb] = count($uids);
                    // fetch extra when filtering noise so the page stays full
                    $page = array_slice(array_reverse($uids), $offset, $relevantOnly ? $limit * 2 : $limit);
                    $fetched = $imap->uidFetchSummaries($page);
                    $snippets = [];
                    try { $snippets = $imap->uidFetchSnippets($page); } catch (Throwable) {}
                    foreach ($page as $uid) {
                        if (!isset($fetched[$uid])) continue;
                        $m = summarize($mb, $mbFolder, $fetched[$uid], snippetText((string) ($snippets[$uid] ?? "")));
                        $m["noise"] = isNoise($m);
                        if ($relevantOnly && $m["noise"] && $q === "") continue;
                        $messages[] = $m;
                    }
                    $imap->logout();
                } catch (Throwable $e) { $totals[$mb] = ["error" => $e->getMessage()]; }
            }
            usort($messages, static fn($a, $b) => $b["timestamp"] <=> $a["timestamp"]);
            $messages = array_slice($messages, 0, $limit);
            jsonOut(["messages" => $messages, "totals" => $totals, "folder" => $folder, "relevantOnly" => $relevantOnly]);
        case "message":
            $mb = (string) ($_GET["mailbox"] ?? ""); $folder = (string) ($_GET["folder"] ?? "INBOX");
            $uid = (int) ($_GET["uid"] ?? 0);
            if (!in_array($mb, Store::MAILBOXES, true) || $uid <= 0) fail("Bad request");
            $imap = imapFor($store, $mb); $imap->select($folder);
            $raw = $imap->uidFetchRaw($uid);
            try { $imap->uidStore($uid, "+FLAGS", ["\\Seen"]); } catch (Throwable) {}
            $imap->logout();
            $parsed = MimeParser::parse($raw); $h = $parsed["headers"];
            $atts = [];
            foreach ($parsed["attachments"] as $i => $a)
                $atts[] = ["index" => $i, "filename" => $a["filename"], "contentType" => $a["contentType"], "size" => $a["size"]];
            jsonOut(["mailbox" => $mb, "folder" => $folder, "uid" => $uid,
                "from" => MimeParser::parseAddressList($h["from"] ?? ""),
                "to" => MimeParser::parseAddressList($h["to"] ?? ""),
                "cc" => MimeParser::parseAddressList($h["cc"] ?? ""),
                "subject" => MimeParser::decodeHeader($h["subject"] ?? "") ?: "(no subject)",
                "date" => isset($h["date"]) ? gmdate("c", strtotime($h["date"]) ?: time()) : null,
                "messageId" => trim($h["message-id"] ?? ""),
                "references" => trim(($h["references"] ?? "") . " " . ($h["message-id"] ?? "")),
                "text" => $parsed["text"], "attachments" => $atts]);
        case "action":
            $b = bodyJson(); $mb = (string) ($b["mailbox"] ?? "");
            $folder = (string) ($b["folder"] ?? "INBOX"); $uid = (int) ($b["uid"] ?? 0);
            $op = (string) ($b["op"] ?? "");
            if (!in_array($mb, Store::MAILBOXES, true) || $uid <= 0) fail("Bad request");
            $imap = imapFor($store, $mb); $imap->select($folder);
            switch ($op) {
                case "read": $imap->uidStore($uid, "+FLAGS", ["\\Seen"]); break;
                case "unread": $imap->uidStore($uid, "-FLAGS", ["\\Seen"]); break;
                case "flag": $imap->uidStore($uid, "+FLAGS", ["\\Flagged"]); break;
                case "unflag": $imap->uidStore($uid, "-FLAGS", ["\\Flagged"]); break;
                case "archive": case "delete":
                    $folders = $imap->listFolders();
                    if ($op === "archive") {
                        $dest = specialFolder($folders, "archive");
                        if ($dest === null) { $imap->createFolder("INBOX.Archive"); $dest = "INBOX.Archive"; }
                    } else $dest = specialFolder($folders, "trash") ?? "INBOX.Trash";
                    if ($dest !== $folder) {
                        $imap->uidCopy($uid, $dest);
                        $imap->uidStore($uid, "+FLAGS", ["\\Deleted"]); $imap->expunge();
                    }
                    break;
                default: fail("Unknown action");
            }
            $imap->logout(); jsonOut(["ok" => true]);
        case "spamcheck":
            $b = bodyJson();
            jsonOut(spamCheck((string) ($b["subject"] ?? ""), (string) ($b["body"] ?? ""),
                (string) ($b["to"] ?? "")));
        case "send":
            $b = bodyJson(); $fromMb = (string) ($b["from"] ?? "");
            if (!in_array($fromMb, Store::MAILBOXES, true)) fail("Choose a From mailbox");
            $cred = $store->getMailboxCred($fromMb);
            if (!$cred) fail("Mailbox $fromMb is not connected.");
            $parseAddrs = static function ($v): array {
                if (is_array($v)) return array_values(array_filter(array_map("trim", $v)));
                return array_values(array_filter(array_map("trim", preg_split("/[,\s]+/", (string) $v) ?: [])));
            };
            $to = $parseAddrs($b["to"] ?? []); $cc = $parseAddrs($b["cc"] ?? []);
            foreach (array_merge($to, $cc) as $addr)
                if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) fail("Invalid email address: $addr");
            if (!$to) fail("Add at least one recipient");
            $subject = trim((string) ($b["subject"] ?? ""));
            if ($subject === "") fail("Add a subject");
            $fromEmail = $fromMb . "@" . Store::DOMAIN;
            // Signature is shown/editable in compose (Chris 2026-12-28), above
            // any quoted reply/forward text. App sends signoffIncludedInBody=true
            // with the signature already in the body: builder must add NONE, so
            // it appears exactly once, where Chris saw it. Old clients without
            // the flag keep the server-added default signoff (stripped from the
            // body first if present, so still never duplicated).
            $defaultSignoff = "Warm regards,\n" . Store::signoff($fromMb);
            $bodyText = (string) ($b["body"] ?? "");
            if (!empty($b["signoffIncludedInBody"])) {
                $signoff = "";
            } else {
                $signoff = trim((string) ($b["signoff"] ?? ""));
                if ($signoff === "" || mb_strlen($signoff) > 500) $signoff = $defaultSignoff;
                $bodyText = rtrim($bodyText);
                foreach (array_unique([$signoff, $defaultSignoff]) as $sig) {
                    if ($sig !== "" && str_ends_with($bodyText, $sig))
                        $bodyText = rtrim(substr($bodyText, 0, -strlen($sig)));
                }
            }
            $built = MessageBuilder::build([
                "track" => false, "fromEmail" => $fromEmail,
                "fromName" => Store::displayName($fromMb),
                "to" => $to, "cc" => $cc, "bcc" => [],
                "subject" => $subject, "bodyText" => $bodyText,
                "signoff" => $signoff,
                "inReplyTo" => $b["inReplyTo"] ?? null,
                "references" => $b["references"] ?? null, "attachments" => [],
            ]);
            $smtp = new SmtpClient(); $smtp->connect();
            $smtp->authLogin($cred["loginUser"], $cred["password"]);
            $smtp->send($fromEmail, array_merge($to, $cc), $built["raw"]); $smtp->quit();
            $savedToSent = false;
            try {
                $imap = imapFor($store, $fromMb);
                $sent = specialFolder($imap->listFolders(), "sent") ?? "INBOX.Sent";
                $imap->append($sent, $built["raw"], ["\\Seen"]); $imap->logout();
                $savedToSent = true;
            } catch (Throwable) {}
            jsonOut(["ok" => true, "savedToSent" => $savedToSent, "messageId" => $built["messageId"]]);
        default:
            fail("unknown_action", 400);
    }
} catch (Throwable $e) {
    fail($e->getMessage(), 500);
}
