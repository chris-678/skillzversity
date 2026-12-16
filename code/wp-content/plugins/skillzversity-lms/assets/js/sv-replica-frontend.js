/* Skillzversity LMS replica — frontend parity (tiny) */
(function () {
  'use strict';
  document.addEventListener('DOMContentLoaded', function () {
    // Gift sent confirmation (free-course gifting redirects with ?sv_gift_sent=1).
    if (/[?&]sv_gift_sent=1/.test(window.location.search)) {
      var note = document.createElement('p');
      note.className = 'sv-gift-sent-note';
      note.textContent = 'Gift sent! The recipient has been enrolled and emailed.';
      var cta = document.querySelector('.sv-enroll-cta');
      if (cta) cta.parentNode.insertBefore(note, cta);
    }
    // Calendar keyboard: left/right arrows move between months.
    var cal = document.querySelector('.sv-calendar');
    if (cal) {
      document.addEventListener('keydown', function (e) {
        var links = cal.querySelectorAll('.sv-calendar__nav a');
        if (links.length < 2) return;
        if (e.key === 'ArrowLeft') window.location.href = links[0].href;
        if (e.key === 'ArrowRight') window.location.href = links[1].href;
      });
    }
  });
})();
