<?php
// Email redesign test harness — sends ONLY to izuchrisa@gmail.com (+svtest alias).
// Captures rendered HTML/text of each mail to /tmp/sv-email-tests/.
$dir = '/tmp/sv-email-tests';
@mkdir($dir, 0777, true);
$GLOBALS['sv_capture'] = [];
add_action('phpmailer_init', function ($phpmailer) use ($dir) {
    $slug = preg_replace('/[^a-z0-9]+/i', '-', (string) $phpmailer->Subject);
    $slug = trim(strtolower($slug), '-');
    file_put_contents("$dir/$slug.html", (string) $phpmailer->Body);
    file_put_contents("$dir/$slug.txt", (string) $phpmailer->AltBody);
    $GLOBALS['sv_capture'][] = $phpmailer->Subject . ' -> ' . implode(',', array_column($phpmailer->getToAddresses(), 0));
}, 99);

$admin_email = get_option('admin_email');
echo "admin_email=$admin_email\n";

// 1) Password reset for chuks (real core flow).
$chuks = get_user_by('login', 'chuks');
if ($chuks) {
    retrieve_password($chuks->user_login);
    echo "reset sent for chuks ({$chuks->user_email})\n";
}

// 2) Temp user for welcome + verification + enrolment + new-user mails.
$test_email = 'izuchrisa+svtest@gmail.com';
$existing = get_user_by('email', $test_email);
if ($existing) { wp_delete_user($existing->ID); }
$uid = wp_insert_user([
    'user_login' => 'svtest20261216',
    'user_email' => $test_email,
    'user_pass' => wp_generate_password(20),
    'first_name' => 'Chris',
    'display_name' => 'Chris Test',
    'role' => 'subscriber',
]);
echo "temp user id=$uid\n";
if (!is_wp_error($uid)) {
    // New-user notifications (user + admin).
    wp_new_user_notification($uid, null, 'both');
    echo "new-user notifications sent\n";
    // Welcome (registration flow).
    if (class_exists('SV_Registration')) {
        SV_Registration::send_welcome($uid, 'Chris', 'learn', false);
        echo "welcome sent\n";
    }
    // Verification.
    if (class_exists('SV_Email_Verification')) {
        SV_Email_Verification::start_verification($uid);
        echo "verification sent\n";
    }
    // Enrolment.
    $courses = get_posts(['post_type' => 'sv_course', 'post_status' => 'publish', 'numberposts' => 1]);
    if ($courses && class_exists('SV_P2_Notifications')) {
        SV_P2_Notifications::on_enrolled($uid, $courses[0]->ID, 'test');
        echo "enrolment sent for course {$courses[0]->ID}\n";
    }
}

// 3) Woo order lifecycle.
$products = wc_get_products(['limit' => 1, 'status' => 'publish']);
if ($products) {
    $order = wc_create_order(['customer_id' => 0]);
    $order->add_product($products[0], 1);
    $order->set_billing_first_name('Chris');
    $order->set_billing_last_name('Ogbuju');
    $order->set_billing_email('izuchrisa@gmail.com');
    $order->set_payment_method('paystack');
    $order->calculate_totals();
    $order->save();
    echo "order created #{$order->get_order_number()} total={$order->get_total()}\n";
    $order->update_status('processing', 'Email redesign test');
    echo "processing set\n";
    $order->update_status('completed', 'Email redesign test');
    echo "completed set\n";
    $refund = wc_create_refund([
        'amount' => round($order->get_total() / 2, 2),
        'order_id' => $order->get_id(),
        'reason' => 'Email redesign test refund',
    ]);
    echo 'refund: ' . (is_wp_error($refund) ? $refund->get_error_message() : 'ok') . "\n";
    // Cleanup: delete refund + order.
    if (!is_wp_error($refund)) { $refund->delete(true); }
    $order->delete(true);
    echo "order cleaned up\n";
}

if (!is_wp_error($uid)) { wp_delete_user($uid); echo "temp user deleted\n"; }

echo "CAPTURED:\n" . implode("\n", $GLOBALS['sv_capture']) . "\n";
