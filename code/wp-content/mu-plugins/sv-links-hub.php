<?php
/** Skillzversity Links Hub — Daily Skill signup form (double opt-in via SV Newsletter). */
if (!defined('ABSPATH')) { exit; }

add_shortcode('sv_links_form', function () {
    $nonce = wp_create_nonce('sv_links_subscribe');
    ob_start(); ?>
    <form class="sv-links-form" novalidate>
        <p><label>First name (optional)<br><input type="text" name="name" autocomplete="name"></label></p>
        <p><label>Email address *<br><input type="email" name="email" required autocomplete="email"></label></p>
        <p><label><input type="checkbox" name="consent" value="1" required> Yes — email me The Daily Skill every weekday. I understand I can unsubscribe anytime with one click, and this never affects any course access.</label></p>
        <p><label><input type="checkbox" name="lanes" value="1"> Also email me the "7 Lanes to Your First $1,000 Online" guide when it opens in January.</label></p>
        <input type="text" name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
        <input type="hidden" name="nonce" value="<?php echo esc_attr($nonce); ?>">
        <button type="submit" class="sv-links-submit">Send me Issue #1 →</button>
        <p class="sv-links-msg" role="status" aria-live="polite"></p>
    </form>
    <script>
    (function(){var f=document.currentScript.previousElementSibling;if(!f||!f.classList.contains('sv-links-form')){return;}
    f.addEventListener('submit',function(e){e.preventDefault();var msg=f.querySelector('.sv-links-msg'),btn=f.querySelector('button');
    if(!f.querySelector('[name=consent]').checked){msg.textContent='Please tick the Daily Skill consent box to continue.';return;}
    btn.disabled=true;var fd=new FormData(f);fd.append('action','sv_links_subscribe');
    fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){msg.textContent=(j&&j.data&&j.data.message)||'';if(j&&j.success){f.reset();}}).catch(function(){msg.textContent='Something went wrong. Please try again.';}).finally(function(){btn.disabled=false;});});})();
    </script>
    <?php return (string) ob_get_clean();
});

function sv_links_subscribe_handler() {
    check_ajax_referer('sv_links_subscribe', 'nonce');
    if (!empty($_POST['website'])) { wp_send_json_success(['message' => 'Thank you!']); }
    if (empty($_POST['consent'])) { wp_send_json_error(['message' => 'Please tick the Daily Skill consent box to continue.'], 400); }
    $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $name  = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
    $lanes = !empty($_POST['lanes']);
    if (!is_email($email)) { wp_send_json_error(['message' => 'Please enter a valid email address.'], 400); }
    if (!class_exists('\\Skillzversity\\Newsletter\\Plugin')) { wp_send_json_error(['message' => 'Signup is temporarily unavailable. Please try again later.'], 500); }
    $source = $lanes ? 'links-hub-lanes' : 'links-hub';
    $result = \Skillzversity\Newsletter\Plugin::subscribe($email, $name, $source);
    wp_mail('support@skillzversity.com', 'Daily Skill signup — links-hub',
        "New Daily Skill signup via /links/\nEmail: {$email}\nName: {$name}\nSource: {$source}\n7 Lanes waitlist: " . ($lanes ? 'yes' : 'no') . "\nConsent basis: form-checkbox (double opt-in confirmation sent)\n");
    wp_send_json_success(['message' => "You're in 🎉 One quick step: check your inbox and click the confirmation link. Issue #1 lands Mon Dec 28."]);
}
add_action('wp_ajax_sv_links_subscribe', 'sv_links_subscribe_handler');
add_action('wp_ajax_nopriv_sv_links_subscribe', 'sv_links_subscribe_handler');

// Form HTML via AJAX (theme page templates may not run shortcodes for guests).
function sv_links_form_html_handler() {
    wp_send_json_success(['html' => do_shortcode('[sv_links_form]')]);
}
add_action('wp_ajax_sv_links_form_html', 'sv_links_form_html_handler');
add_action('wp_ajax_nopriv_sv_links_form_html', 'sv_links_form_html_handler');
