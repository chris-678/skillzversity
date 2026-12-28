<?php
/**
 * Plugin Name: Skillzversity Admin Tidy
 * Description: Hides repetitive promotional and already-handled admin notices so the dashboard stays clean. Real errors and update notices still show.
 */
add_action('admin_footer', function () {
    ?>
    <script>
    (function(){
      var hide = [
        'Stripe Optimized Checkout',
        'optimize the Wordfence Web Application Firewall',
        'Do you want Wordfence to stay up-to-date automatically',
        'WordPress.com requests to your site are being blocked'
      ];
      document.querySelectorAll('.notice, .updated, .error').forEach(function(el){
        var t = el.textContent || '';
        for (var i=0;i<hide.length;i++) {
          if (t.indexOf(hide[i]) !== -1) { el.style.display='none'; break; }
        }
      });
    })();
    </script>
    <?php
});
