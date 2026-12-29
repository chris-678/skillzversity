<?php
// Amara proactive engine + feed endpoint. Aggregate data only.
// Nothing external sends/posts/spends: feed items and drafts wait for Chris.
$SV_CLI = (php_sapi_name() === 'cli');
if (!defined('ABSPATH')) {
    require_once dirname(__DIR__) . "/wp-load.php";
}
define('SV_AGENT_DIR', '/home/elajremo/sales-agent');
define('SV_FEED_FILE', SV_AGENT_DIR . '/feed.json');
define('SV_STATE_FILE', SV_AGENT_DIR . '/proactive-state.json');
define('SV_PUSH_FILE', SV_AGENT_DIR . '/push-subscriptions.json');
define('SV_VAPID_FILE', SV_AGENT_DIR . '/.vapid.json');

function sv_tz() { return new DateTimeZone('America/Toronto'); }
function sv_now() { return new DateTimeImmutable('now', sv_tz()); }
function sv_load_json($file, $default) {
    if (!file_exists($file)) return $default;
    $d = json_decode(file_get_contents($file), true);
    return is_array($d) ? $d : $default;
}
function sv_save_json($file, $data, $mode = 0640) {
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0750, true);
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    chmod($file, $mode);
}
function sv_feed() {
    $f = sv_load_json(SV_FEED_FILE, ['items' => [], 'updated' => null]);
    if (!isset($f['items']) || !is_array($f['items'])) $f['items'] = [];
    return $f;
}
function sv_snapshot() {
    global $wpdb;
    $now = sv_now(); $today = $now->format('Y-m-d');
    $yest = $now->modify('-1 day')->format('Y-m-d');
    $d7 = $now->modify('-6 days')->format('Y-m-d');
    if (class_exists('SV_Full_Traffic')) { try { SV_Full_Traffic::parse_logs(); } catch (Throwable $e) {} }
    $traffic = function ($a, $b) {
        if (!class_exists('SV_Full_Traffic')) return ['human_pageviews' => 0, 'est_uniques' => 0, 'bot_pageviews' => 0];
        $t = SV_Full_Traffic::totals($a, $b);
        return ['human_pageviews' => (int)($t['human_pageviews'] ?? 0),
                'est_uniques' => (int)($t['est_uniques'] ?? 0),
                'bot_pageviews' => (int)($t['bot_pageviews'] ?? 0)];
    };
    $top = function ($type) use ($d7, $today) {
        if (!class_exists('SV_Full_Traffic')) return [];
        return array_map(fn($r) => ['key' => $r['dim_key'], 'human' => (int)$r['hpv']],
            SV_Full_Traffic::top_dim($type, $d7, $today, 5));
    };
    $enroll = [];
    foreach ($wpdb->get_results("SELECT status,COUNT(*) c FROM {$wpdb->prefix}sv_enrollments GROUP BY status", ARRAY_A) as $r)
        $enroll[$r['status']] = (int)$r['c'];
    return [
        'at' => $now->format('Y-m-d H:i:s'), 'date' => $today,
        'users' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"),
        'users_new_24h' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)"),
        'users_new_7d' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)"),
        'enrollments' => $enroll,
        'enrollments_total' => array_sum($enroll),
        'subscribers' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_subscribers"),
        'resume_translations' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_resume_translations"),
        'resume_24h' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_resume_translations WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)"),
        'orders_paid' => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE status IN ('wc-completed','wc-processing','completed','processing')"),
        'traffic_today' => $traffic($today, $today),
        'traffic_yesterday' => $traffic($yest, $yest),
        'traffic_7d' => $traffic($d7, $today),
        'top_pages_7d' => $top('page'),
        'tools_7d' => $top('tool'),
        'referrers_7d' => $top('referrer'),
    ];
}
function sv_add_item(&$feed, $key, $type, $title, $body, $severity = 'info', $draft = null, $source = null) {
    foreach ($feed['items'] as $it) if (($it['key'] ?? '') === $key) return false;
    $item = [
        'id' => substr(sha1($key), 0, 12), 'key' => $key, 'type' => $type,
        'title' => $title, 'body' => $body, 'severity' => $severity,
        'created' => sv_now()->format('Y-m-d H:i:s'), 'read' => false,
        'dismissed' => false, 'approved' => false,
    ];
    if ($draft) $item['draft'] = $draft;
    if ($source) $item['source'] = $source;
    array_unshift($feed['items'], $item);
    return true;
}
function sv_sales_tip($date) {
    $tips = [
        ['tip' => 'Personally follow up with every Resume Builder user within one hour of use, one short plain message, one clear ask.', 'impact' => 'Higher reply and enrolment chance from warm intent', 'effort' => 'Low, drafts queued for approval'],
        ['tip' => 'Put one clear next step on the Resume Builder result screen: match this resume to real jobs in Job Tracker.', 'impact' => 'More tool-to-tool movement, more registered users', 'effort' => 'Low copy change, needs Chris approval'],
        ['tip' => 'Send subscribers one short Excel career tip with the US$13.99 course link, no hype, one ask.', 'impact' => 'Reactivates the 1,117 subscriber list toward a first sale', 'effort' => 'Low, draft first'],
        ['tip' => 'Ask every new registration one question: what job are you aiming for. Reply with the right course path.', 'impact' => 'Personal path converts better than a catalogue blast', 'effort' => 'Medium, daily drafts'],
        ['tip' => 'Show one real student project or instructor clip beside every course price.', 'impact' => 'Trust at the decision moment, fewer price objections', 'effort' => 'Medium, needs real assets only'],
        ['tip' => 'Offer a free 15 minute career path chat to warm leads instead of a discount.', 'impact' => 'Trust and clarity close better than price cuts', 'effort' => 'Medium, Chris time only for hot leads'],
        ['tip' => 'Run one market research sweep weekly: competitor price anchor, proof claim and community question, cited, then propose one experiment.', 'impact' => 'Offer stays sharp against real alternatives', 'effort' => 'Low, Amara research tools, approval-first'],
        ['tip' => 'Score segments in aggregate every brief: subscribers, active, paused held to gate, Career Tools visitors. Sell to intent, not vanity.', 'impact' => 'Follow-up effort goes where money is likeliest', 'effort' => 'Low, pipeline analysis tool'],
        ['tip' => 'Track weekly growth rate of registrations and Resume Builder completions, and report the rate, not vanity views.', 'impact' => 'Clear signal on what is actually compounding', 'effort' => 'Low, Amara already watches it'],
    ];
    return $tips[abs(crc32($date . 'tip')) % count($tips)];
}
function sv_draft_rotation($date) {
    $pool = [
        ['segment' => 'Resume Builder users', 'title' => 'Finish your resume, then match it to a job',
         'body' => 'Hi, you started building your resume with Skillzversity. Your progress is saved. Finish it free, download it, then use Job Tracker to match it against real roles. Want me to send you the link to continue?'],
        ['segment' => 'Subscribers who have not bought', 'title' => 'Start with Excel, the career skill employers ask for',
         'body' => 'Hi, Skillzversity Data Analysis with Microsoft Excel is US$13.99 and taught by a real instructor showing AI at work. You build real projects you can show an employer. Want the course link and the full outline?'],
        ['segment' => 'Career Tools visitors', 'title' => 'Practice the interview before the real one',
         'body' => 'Hi, Interview Practice Studio lets you rehearse real interview questions and get scored feedback before the real interview. Your first session is free. Want the link to try it?'],
        ['segment' => 'Subscribers who have not bought', 'title' => 'Power BI, the skill behind the dashboard',
         'body' => 'Hi, Business Intelligence with Power BI is US$13.99 at Skillzversity, taught by a real instructor showing AI at work, with projects you can show an employer. Want the course link and outline?'],
    ];
    // Paused students stay out until the Dec 29 trust gate decision.
    return $pool[abs(crc32($date)) % count($pool)];
}
function sv_curriculum() {
    return [
        ['topic' => 'Do things that do not scale: recruit first users manually', 'source' => 'Paul Graham, Y Combinator', 'url' => 'https://www.paulgraham.com/ds.html'],
        ['topic' => 'How to get your first customers: founders sell, short plain emails, charge early', 'source' => 'Y Combinator Startup School', 'url' => 'https://www.startupschool.org/'],
        ['topic' => 'Sales follow-up cadence: fast first reply, value in every touch, one clear next step', 'source' => 'HubSpot Sales Blog', 'url' => 'https://blog.hubspot.com/sales'],
        ['topic' => 'Pricing and willingness to pay', 'source' => 'Y Combinator library', 'url' => 'https://www.ycombinator.com/library'],
        ['topic' => 'Retention and onboarding: time to first value', 'source' => 'HubSpot Sales Blog', 'url' => 'https://blog.hubspot.com/sales'],
        ['topic' => 'Growth loops and weekly growth rate', 'source' => 'Y Combinator Startup School', 'url' => 'https://www.startupschool.org/'],
        ['topic' => 'Objection handling and discovery questions', 'source' => 'HubSpot Sales Blog', 'url' => 'https://blog.hubspot.com/sales'],
        ['topic' => 'Elite market research: competitor positioning, price anchors, proof and distribution', 'source' => 'Udemy/Coursera/DataCamp public pages, verify live', 'url' => 'https://www.udemy.com/'],
        ['topic' => 'Offer design: bundle, guarantee boundaries, pay-once vs subscription experiments', 'source' => 'Y Combinator library', 'url' => 'https://www.ycombinator.com/library'],
        ['topic' => 'Community intent research: beginner data career questions, 9 helpful to 1 mention, drafts only', 'source' => 'Reddit r/excel and r/DataAnalysisCareers rules first', 'url' => 'https://www.reddit.com/r/excel/'],
        ['topic' => 'Funnel analysis: traffic to registration to activation to first paid order', 'source' => 'Y Combinator Startup School', 'url' => 'https://www.startupschool.org/'],
    ];
}
function sv_study_session(&$feed, &$state, $force = false) {
    $today = sv_now()->format('Y-m-d');
    if (!$force && (($state['last_study_date'] ?? '') === $today)) return false;
    $cur = sv_curriculum();
    $idx = (int)($state['study_index'] ?? 0) % count($cur);
    $lesson = $cur[$idx];
    // Try to fetch a fresh headline from the source RSS where allowed; summaries only.
    $headline = '';
    $rss = ['https://blog.hubspot.com/sales/rss.xml', 'https://www.ycombinator.com/blog/rss/'];
    foreach ($rss as $url) {
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'user_agent' => 'SkillzversityAmara/1.0 (learning summaries)']]);
        $xml = @file_get_contents($url, false, $ctx);
        if ($xml && preg_match('/<item>.*?<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/title>/s', $xml, $m)) {
            $headline = trim(html_entity_decode(strip_tags($m[1]))); break;
        }
    }
    $experiments = [
        'Manually recruit 10 Resume Builder users this week with a personal follow-up draft each, instead of waiting for traffic. Measure replies.',
        'Send one short plain-text follow-up (6 sentences max, one clear ask) to subscribers who have not bought, draft first for your approval.',
        'Reply to every new registration within one hour with a personal welcome draft. Measure activation to first lesson or tool use.',
        'Test one clear price anchor on the Excel course page copy draft: US$13.99 beside the career outcome, no discount invented.',
        'Shorten time to first value: draft a 3-step starter path for new students, Resume Builder first, then one Excel lesson.',
        'Track weekly growth rate of registrations and tool completions, not vanity pageviews. Report the rate every Monday.',
        'Prepare objection replies for price, trust, and time, in calm plain language, ready for your approval before any use.',
    ];
    $exp = $experiments[$idx % count($experiments)];
    $body = 'Studied: ' . $lesson['topic'] . ' (' . $lesson['source'] . ').'
        . ($headline ? ' Latest from my reading feeds: "' . $headline . '".' : '')
        . ' My lesson in one line: early sales is manual, personal, and fast; systems come after proof.'
        . ' Proposed experiment for Skillzversity: ' . $exp
        . ' Nothing runs without your approval.';
    $added = sv_add_item($feed, 'study-' . $today . '-' . $idx, 'learning',
        'Amara learned: ' . $lesson['topic'], $body, 'learning',
        ['segment' => 'Proposed experiment', 'title' => 'Experiment from today\'s lesson', 'body' => $exp],
        ['name' => $lesson['source'], 'url' => $lesson['url']]);
    $state['last_study_date'] = $today;
    $state['study_index'] = $idx + 1;
    // Append summary to her memory/playbook on the server.
    $mem = SV_AGENT_DIR . '/agent/memory.md';
    if (is_dir(dirname($mem))) {
        file_put_contents($mem, "\n- " . $today . " study: " . $lesson['topic'] . " (" . $lesson['url'] . "). Experiment proposed: " . $exp . "\n", FILE_APPEND | LOCK_EX);
    }
    return $added;
}
function sv_run_proactive($forceBrief = false, $forceStudy = false) {
    $feed = sv_feed();
    $state = sv_load_json(SV_STATE_FILE, []);
    $prev = $state['snapshot'] ?? null;
    $snap = sv_snapshot();
    $now = sv_now(); $today = $snap['date']; $new = 0;
    $add = function (...$a) use (&$feed, &$new) { if (sv_add_item($feed, ...$a)) $new++; };

    // Morning brief: once a day, from 07:00 Toronto (or forced first run).
    if ($forceBrief || ((int)$now->format('H') >= 7 && (($state['last_brief_date'] ?? '') !== $today))) {
        $tools = $snap['tools_7d'][0] ?? null;
        $body = 'Good morning Chris. Traffic today so far: ' . number_format($snap['traffic_today']['human_pageviews'])
            . ' pageviews, about ' . number_format($snap['traffic_today']['est_uniques']) . ' visitors. '
            . 'Last 7 days: ' . number_format($snap['traffic_7d']['human_pageviews']) . ' pageviews. '
            . 'Pipeline: ' . number_format($snap['users']) . ' registered users (' . $snap['users_new_7d'] . ' new in 7 days), '
            . number_format($snap['enrollments_total']) . ' enrolments, ' . number_format($snap['subscribers']) . ' subscribers, '
            . $snap['resume_translations'] . ' Resume Builder translations. '
            . ($tools ? 'Most used tool this week: ' . $tools['key'] . ' (' . number_format($tools['human']) . ' views). ' : '')
            . 'Hot leads individually identified: 0, honestly. Sales tip from me, unasked: ' . sv_sales_tip($today)['tip'] . ' Expected impact: ' . sv_sales_tip($today)['impact'] . '. Effort: ' . sv_sales_tip($today)['effort'] . '. My recommendation today: approve one follow-up draft below and I will queue it ready. Nothing sends without you.';
        $add('brief-' . $today, 'brief', 'Morning sales brief, ' . $today, $body, 'brief', sv_draft_rotation($today));
        $state['last_brief_date'] = $today;
    }
    // Self-learning study session: once a day from 06:00 Toronto.
    if ($forceStudy || (int)$now->format('H') >= 6) {
        if (sv_study_session($feed, $state, $forceStudy)) $new++;
    }
    // Changes since last snapshot.
    if ($prev) {
        $du = $snap['users'] - (int)($prev['users'] ?? $snap['users']);
        if ($du > 0) $add('users-' . $today . '-' . $snap['users'], 'pipeline',
            $du . ' new registration' . ($du > 1 ? 's' : '') . ' noticed',
            'Registered users moved to ' . number_format($snap['users']) . '. Fast personal follow-up wins. I drafted a welcome for your approval.',
            'hot', ['segment' => 'New registrations', 'title' => 'Welcome, here is your fastest start',
            'body' => 'Hi, welcome to Skillzversity. Your fastest start is the free Resume Builder, then one lesson from a real instructor showing AI at work. Want me to point you to the right course for your goal?']);
        $dr = $snap['resume_translations'] - (int)($prev['resume_translations'] ?? $snap['resume_translations']);
        if ($dr > 0) $add('resume-' . $today . '-' . $snap['resume_translations'], 'pipeline',
            'Resume Builder used ' . $dr . ' more time' . ($dr > 1 ? 's' : ''),
            'Total translations now ' . $snap['resume_translations'] . '. These people showed intent. A finish-and-match follow-up draft is ready for your approval.',
            'hot', sv_draft_rotation($today));
        $de = $snap['enrollments_total'] - (int)($prev['enrollments_total'] ?? $snap['enrollments_total']);
        if ($de !== 0) $add('enroll-' . $today . '-' . $snap['enrollments_total'], 'pipeline',
            'Enrolments changed by ' . ($de > 0 ? '+' : '') . $de,
            'Enrolments now ' . number_format($snap['enrollments_total']) . ' (active ' . ($snap['enrollments']['active'] ?? 0)
            . ', paused ' . ($snap['enrollments']['paused'] ?? 0) . ', completed ' . ($snap['enrollments']['completed'] ?? 0) . ').', 'info');
        $do = $snap['orders_paid'] - (int)($prev['orders_paid'] ?? $snap['orders_paid']);
        if ($do > 0) $add('orders-' . $today . '-' . $snap['orders_paid'], 'money',
            'Paid order movement: +' . $do,
            'Paid orders count moved to ' . $snap['orders_paid'] . '. Check Stripe/WooCommerce to confirm amount. I invented nothing here.', 'hot');
    }
    // Traffic spike / drop vs yesterday (full-day yesterday, today so far).
    $t = $snap['traffic_today']['human_pageviews']; $y = $snap['traffic_yesterday']['human_pageviews'];
    if ($y >= 100 && $t >= $y * 1.4) $add('spike-' . $today, 'traffic', 'Traffic spike today',
        'Today already ' . number_format($t) . ' pageviews vs ' . number_format($y) . ' all yesterday. Something is working. Top pages this week: '
        . implode(', ', array_map(fn($p) => $p['key'] . ' (' . $p['human'] . ')', array_slice($snap['top_pages_7d'], 0, 3))) . '.', 'hot');
    if ($y >= 100 && (int)$now->format('H') >= 18 && $t < $y * 0.5) $add('drop-' . $today, 'traffic', 'Traffic is quiet today',
        'Today ' . number_format($t) . ' pageviews vs ' . number_format($y) . ' yesterday. Distribution is the lever. A promo draft is ready for your approval, nothing posts without you.',
        'info', sv_draft_rotation($today));
    // Daily proactive sales tip, unasked (soul trait).
    $tip = sv_sales_tip($today);
    $add('tip-' . $today, 'tip', 'Amara sales tip, unasked',
        $tip['tip'] . ' Expected impact: ' . $tip['impact'] . '. Effort: ' . $tip['effort'] . '. I suggest freely, I execute only with your approval.',
        'info', ['segment' => 'Sales tip experiment', 'title' => 'Try this tip', 'body' => $tip['tip']]);
    // Daily queued draft + stale draft reminder.
    $add('draft-' . $today, 'draft', 'Follow-up draft queued for your approval',
        'Segment: ' . sv_draft_rotation($today)['segment'] . '. Approve marks it approved only, it does not send.', 'info', sv_draft_rotation($today));
    foreach ($feed['items'] as $it) {
        if (!empty($it['draft']) && empty($it['approved']) && empty($it['dismissed'])
            && strtotime($it['created']) < time() - 48 * 3600) {
            $add('stale-' . $it['id'] . '-' . $today, 'reminder', 'A draft is waiting over 2 days',
                '"' . $it['title'] . '" is still awaiting your decision. Approve, ask me to rewrite it, or dismiss it.', 'info');
            break;
        }
    }
    $feed['items'] = array_slice($feed['items'], 0, 80);
    $feed['updated'] = $now->format('Y-m-d H:i:s');
    $feed['snapshot'] = $snap;
    sv_save_json(SV_FEED_FILE, $feed);
    $state['snapshot'] = $snap; $state['last_run'] = $now->format('Y-m-d H:i:s');
    sv_save_json(SV_STATE_FILE, $state);
    if ($new > 0) sv_push_notify();
    return ['new_items' => $new, 'snapshot' => $snap, 'feed' => $feed];
}
/* ---- Web push (no payload, VAPID) ---- */
function sv_b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function sv_vapid() {
    $v = sv_load_json(SV_VAPID_FILE, []);
    if (!empty($v['public']) && !empty($v['private_pem'])) return $v;
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$key) return null;
    openssl_pkey_export($key, $pem);
    $det = openssl_pkey_get_details($key);
    $pub = "\x04" . str_pad($det['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($det['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $v = ['public' => sv_b64u($pub), 'private_pem' => $pem];
    sv_save_json(SV_VAPID_FILE, $v, 0600);
    return $v;
}
function sv_push_notify() {
    $subs = sv_load_json(SV_PUSH_FILE, []);
    $v = sv_vapid();
    if (!$subs || !$v) return 0;
    $sent = 0;
    foreach ($subs as $sub) {
        $endpoint = $sub['endpoint'] ?? ''; if (!$endpoint) continue;
        $parts = parse_url($endpoint); $aud = $parts['scheme'] . '://' . $parts['host'];
        $header = sv_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = sv_b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:info@skillzversity.com']));
        $unsigned = $header . '.' . $claims;
        $pkey = openssl_pkey_get_private($v['private_pem']);
        if (!openssl_sign($unsigned, $der, $pkey, OPENSSL_ALGO_SHA256)) continue;
        // DER -> raw r||s
        $off = 2; if (ord($der[1]) & 0x80) $off += ord($der[1]) & 0x7f;
        $rlen = ord($der[$off + 1]); $r = substr($der, $off + 2, $rlen);
        $soff = $off + 2 + $rlen; $slen = ord($der[$soff + 1]); $s = substr($der, $soff + 2, $slen);
        $raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
        $jwt = $unsigned . '.' . sv_b64u($raw);
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => '',
            CURLOPT_HTTPHEADER => ['TTL: 86400', 'Authorization: vapid t=' . $jwt . ', k=' . $v['public']],
            CURLOPT_TIMEOUT => 10]);
        curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code >= 200 && $code < 300) $sent++;
    }
    return $sent;
}
/* ---- Entry points ---- */
if ($SV_CLI) {
    $force = in_array('--force', $argv ?? [], true);
    $r = sv_run_proactive($force, $force);
    echo 'Amara proactive run ' . sv_now()->format('Y-m-d H:i:s') . ' Toronto, new items: ' . $r['new_items'] . "\n";
    foreach (array_slice($r['feed']['items'], 0, 5) as $it) echo '- [' . $it['type'] . '] ' . $it['title'] . "\n";
    exit;
}
if (!is_user_logged_in() || !current_user_can('manage_options')) {
    http_response_code(403); header('Content-Type: application/json');
    echo json_encode(['error' => 'login_required']); exit;
}
header('Content-Type: application/json'); header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$in = json_decode(file_get_contents('php://input'), true);
$action = is_array($in) ? ($in['action'] ?? '') : '';
if ($action === 'run') {
    $r = sv_run_proactive(true, false);
    echo json_encode(['ok' => true, 'new_items' => $r['new_items']]); exit;
}
if ($action === 'subscribe' && !empty($in['subscription']['endpoint'])) {
    $subs = sv_load_json(SV_PUSH_FILE, []);
    $subs = array_values(array_filter($subs, fn($s) => ($s['endpoint'] ?? '') !== $in['subscription']['endpoint']));
    $subs[] = $in['subscription'];
    sv_save_json(SV_PUSH_FILE, $subs, 0600);
    echo json_encode(['ok' => true, 'subscriptions' => count($subs)]); exit;
}
if (in_array($action, ['dismiss', 'read', 'approve'], true) && !empty($in['id'])) {
    $feed = sv_feed();
    foreach ($feed['items'] as &$it) {
        if ($it['id'] === $in['id']) {
            if ($action === 'dismiss') $it['dismissed'] = true;
            if ($action === 'read') $it['read'] = true;
            if ($action === 'approve') { $it['approved'] = true; $it['read'] = true; }
        }
    }
    unset($it); sv_save_json(SV_FEED_FILE, $feed);
    echo json_encode(['ok' => true, 'note' => $action === 'approve' ? 'Approved only. Nothing sent.' : 'Done']); exit;
}
$feed = sv_feed();
$items = array_values(array_filter($feed['items'], fn($i) => empty($i['dismissed'])));
$vapid = sv_vapid();
echo json_encode([
    'updated' => $feed['updated'] ?? null,
    'unread' => count(array_filter($items, fn($i) => empty($i['read']))),
    'items' => array_slice($items, 0, 30),
    'snapshot' => $feed['snapshot'] ?? null,
    'vapid_public' => $vapid['public'] ?? null,
    'schedule' => 'Checks every 30 minutes. Study session daily from 06:00 Toronto. Morning brief daily from 07:00 Toronto.',
]);
