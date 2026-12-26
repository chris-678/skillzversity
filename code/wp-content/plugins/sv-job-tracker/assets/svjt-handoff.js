/* Job Tracker deep-link handoff: when a user jumps from a tracked job
   or agent queue match to the Resume Builder or Interview Studio,
   prefill the job posting field for that exact job. An explicit
   handoff click wins over a saved draft (JT S-3). */
(function () {
  'use strict';
  if (window.location.search.indexOf('from=job-tracker') === -1
    && window.location.search.indexOf('from=career-agent') === -1) return;
  var raw = null;
  try { raw = localStorage.getItem('svjt_handoff'); } catch (e) { return; }
  if (!raw) return;
  var data;
  try { data = JSON.parse(raw); } catch (e) {
    try { localStorage.removeItem('svjt_handoff'); } catch (err) {}
    return;
  }
  if (!data || !data.posting) return;
  if (data.at && Date.now() - data.at > 3600000) {
    try { localStorage.removeItem('svjt_handoff'); } catch (e) {}
    return;
  }
  function fill() {
    var ids = ['svrb-job', 'svip-posting'];
    for (var i = 0; i < ids.length; i++) {
      var el = document.getElementById(ids[i]);
      if (el) {
        el.value = data.posting;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        try { localStorage.removeItem('svjt_handoff'); } catch (e) {}
        return true;
      }
    }
    return false;
  }
  if (fill()) return;
  var observer = new MutationObserver(function () {
    if (fill()) observer.disconnect();
  });
  observer.observe(document.body, { childList: true, subtree: true });
  setTimeout(function () { observer.disconnect(); }, 30000);
})();
