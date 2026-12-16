/* Skillzversity LMS replica — learning bundle (segments 7–12) */
(function () {
  'use strict';
  if (!window.SVR) return;
  var qs = SVR.qs, qsa = SVR.qsa;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function badge(text, tone) {
    return '<span class="sv-rp__badge sv-rp__badge--' + tone + '">' + esc(text) + '</span>';
  }
  function debounce(fn, ms) {
    var t; return function () { var a = arguments, self = this; clearTimeout(t); t = setTimeout(function () { fn.apply(self, a); }, ms); };
  }

  document.addEventListener('DOMContentLoaded', function () {

    /* ---------------- Announcements modal ---------------- */
    var annModal = qs('#svr-ann-modal');
    if (annModal) {
      var annTitle = qs('#svr-ann-modal-title');
      qsa('[data-svr-ann-new]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          qs('#svr-ann-id').value = '0';
          qs('#svr-ann-title').value = '';
          qs('#svr-ann-body').value = '';
          qs('#svr-ann-pinned').checked = false;
          qs('#svr-ann-push').checked = true;
          qs('#svr-ann-email').checked = true;
          if (annTitle) annTitle.textContent = 'Add New Announcement';
        });
      });
      qsa('[data-svr-ann-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          qs('#svr-ann-id').value = btn.getAttribute('data-svr-ann-edit') || '0';
          qs('#svr-ann-course').value = btn.getAttribute('data-ann-course') || '0';
          qs('#svr-ann-title').value = btn.getAttribute('data-ann-title') || '';
          qs('#svr-ann-body').value = btn.getAttribute('data-ann-body') || '';
          qs('#svr-ann-pinned').checked = btn.getAttribute('data-ann-pinned') === '1';
          qs('#svr-ann-push').checked = false;
          qs('#svr-ann-email').checked = false;
          if (annTitle) annTitle.textContent = 'Edit Announcement';
        });
      });
      var publish = qs('#svr-ann-publish');
      if (publish) {
        publish.addEventListener('click', function () {
          var title = qs('#svr-ann-title').value.trim();
          var body = qs('#svr-ann-body').value.trim();
          if (!title || !body) { SVR.toast('Title and Summary are required.', 'error'); return; }
          publish.disabled = true;
          SVR.ajax('svr_announcement_save', {
            id: qs('#svr-ann-id').value,
            course_id: qs('#svr-ann-course').value,
            title: title,
            body: body,
            pinned: qs('#svr-ann-pinned').checked ? '1' : '0',
            push: qs('#svr-ann-push').checked ? '1' : '0',
            email: qs('#svr-ann-email').checked ? '1' : '0'
          }).then(function (res) {
            SVR.toast(res.message || 'Announcement published.', 'success');
            window.location.reload();
          }).catch(function (err) { SVR.toast(err.message, 'error'); })
            .finally(function () { publish.disabled = false; });
        });
      }
    }

    /* ---------------- Assignment grading ---------------- */
    var gradePoints = qs('#svr-grade-points');
    if (gradePoints) {
      var derived = qs('#svr-grade-derived');
      var updateDerived = function () {
        var total = parseFloat(gradePoints.getAttribute('data-total')) || 100;
        var minPass = parseFloat(gradePoints.getAttribute('data-min-pass')) || 0;
        var points = parseFloat(gradePoints.value);
        if (isNaN(points)) { derived.textContent = 'Minimum pass: ' + minPass + ' of ' + total + ' points.'; return; }
        var pct = total > 0 ? Math.round((points / total) * 10000) / 100 : 0;
        derived.textContent = points >= minPass
          ? 'Auto result: Pass (' + pct + '% — minimum pass is ' + minPass + ').'
          : 'Auto result: Fail (' + pct + '% — minimum pass is ' + minPass + ').';
      };
      gradePoints.addEventListener('input', updateDerived);
      updateDerived();
      var gradeSave = qs('#svr-grade-save');
      gradeSave.addEventListener('click', function () {
        gradeSave.disabled = true;
        SVR.ajax('svr_assignment_grade', {
          submission_id: gradeSave.getAttribute('data-submission-id'),
          points: gradePoints.value,
          result: qs('#svr-grade-result').value,
          feedback: qs('#svr-grade-feedback').value
        }).then(function (res) {
          SVR.toast(res.message || 'Grade saved.', 'success');
          window.location.reload();
        }).catch(function (err) { SVR.toast(err.message, 'error'); })
          .finally(function () { gradeSave.disabled = false; });
      });
    }

    /* ---------------- Quiz attempt review ---------------- */
    qsa('[data-svr-mark]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        btn.disabled = true;
        SVR.ajax('svr_attempt_mark', {
          attempt_id: btn.getAttribute('data-attempt-id'),
          question_id: btn.getAttribute('data-question-id'),
          correct: btn.getAttribute('data-correct')
        }).then(function (res) {
          SVR.toast(res.message || 'Updated.', 'success');
          var row = qs('[data-svr-qrow="' + res.question_id + '"]');
          if (row) {
            var cell = qs('[data-svr-qresult]', row);
            if (cell) cell.innerHTML = res.correct ? badge('Correct', 'green') : badge('Incorrect', 'red');
          }
          var em = qs('[data-svr-earned-marks]'); if (em) em.textContent = Number(res.earned).toLocaleString(undefined, { maximumFractionDigits: 2 });
          var ep = qs('[data-svr-earned-pct]'); if (ep) ep.textContent = Number(res.score_percent).toLocaleString(undefined, { maximumFractionDigits: 2 });
          var rb = qs('[data-svr-attempt-result]');
          if (rb) {
            rb.innerHTML = res.result === 'pass' ? badge('Pass', 'green') : (res.result === 'pending' ? badge('Pending', 'amber') : badge('Fail', 'red'));
          }
        }).catch(function (err) { SVR.toast(err.message, 'error'); })
          .finally(function () { btn.disabled = false; });
      });
    });
    var fbSave = qs('#svr-attempt-feedback-save');
    if (fbSave) {
      fbSave.addEventListener('click', function () {
        fbSave.disabled = true;
        SVR.ajax('svr_attempt_feedback', {
          attempt_id: fbSave.getAttribute('data-attempt-id'),
          feedback: qs('#svr-attempt-feedback').value
        }).then(function (res) { SVR.toast(res.message || 'Feedback saved.', 'success'); })
          .catch(function (err) { SVR.toast(err.message, 'error'); })
          .finally(function () { fbSave.disabled = false; });
      });
    }

    /* ---------------- Q&A reply ---------------- */
    var qaSave = qs('#svr-qa-reply-save');
    if (qaSave) {
      qaSave.addEventListener('click', function () {
        var body = qs('#svr-qa-reply-body').value.trim();
        if (!body) { SVR.toast('Write your answer first.', 'error'); return; }
        qaSave.disabled = true;
        SVR.ajax('svr_qa_reply', { thread_id: qaSave.getAttribute('data-thread-id'), body: body })
          .then(function (res) { SVR.toast(res.message || 'Reply posted.', 'success'); window.location.reload(); })
          .catch(function (err) { SVR.toast(err.message, 'error'); })
          .finally(function () { qaSave.disabled = false; });
      });
    }

    /* ---------------- Enrol wizard ---------------- */
    var wizard = qs('#svr-enroll-wizard');
    if (!wizard) return;

    var state = {
      target: null,
      selected: {},       /* id -> {id,name,email} */
      csvNew: {},         /* email -> {email,name} (accounts created on Enroll Now) */
      coursePage: 1, coursePages: 1, courseSearch: '',
      studentPage: 1, studentPages: 1, studentSearch: '',
      pickerChecked: {}   /* id -> {id,name,email} */
    };

    var enrollNowBtn = qs('#svr-enroll-now');
    function refreshEnrollNow() {
      var count = Object.keys(state.selected).length + Object.keys(state.csvNew).length;
      enrollNowBtn.disabled = !(state.target && count > 0);
      enrollNowBtn.textContent = count > 0 ? 'Enroll Now (' + count + ')' : 'Enroll Now';
    }

    function renderSelected() {
      var wrap = qs('#svr-enroll-selected');
      var ids = Object.keys(state.selected);
      var emails = Object.keys(state.csvNew);
      if (!ids.length && !emails.length) {
        wrap.innerHTML = '<p class="sv-rp__muted">No students added yet.</p>';
        refreshEnrollNow();
        return;
      }
      var html = '<ul class="svr-selected-list">';
      ids.forEach(function (id) {
        var s = state.selected[id];
        html += '<li><span><strong>' + esc(s.name) + '</strong> <span class="sv-rp__muted">' + esc(s.email) + '</span></span>'
          + '<button type="button" class="svr-chip-remove" data-remove-student="' + esc(id) + '" aria-label="Remove">×</button></li>';
      });
      emails.forEach(function (email) {
        var s = state.csvNew[email];
        html += '<li><span><strong>' + esc(s.name || email) + '</strong> <span class="sv-rp__muted">' + esc(email) + '</span> ' + badge('New account', 'purple') + '</span>'
          + '<button type="button" class="svr-chip-remove" data-remove-csv="' + esc(email) + '" aria-label="Remove">×</button></li>';
      });
      html += '</ul>';
      wrap.innerHTML = html;
      qsa('[data-remove-student]', wrap).forEach(function (btn) {
        btn.addEventListener('click', function () { delete state.selected[btn.getAttribute('data-remove-student')]; renderSelected(); });
      });
      qsa('[data-remove-csv]', wrap).forEach(function (btn) {
        btn.addEventListener('click', function () { delete state.csvNew[btn.getAttribute('data-remove-csv')]; renderSelected(); });
      });
      refreshEnrollNow();
    }

    function renderSummary() {
      var dl = qs('#svr-enroll-summary');
      if (!state.target) { dl.innerHTML = ''; return; }
      var s = state.target;
      var rows = [
        ['Course', s.title],
        ['Date', s.date || '—'],
        ['Duration', s.duration || '—'],
        ['Students', Number(s.students || 0).toLocaleString()],
        ['Price', s.price || 'Free']
      ];
      dl.innerHTML = rows.map(function (r) {
        var val = esc(r[1]);
        if (r[0] === 'Price' && s.price_regular) val += ' <del>' + esc(s.price_regular) + '</del>';
        return '<div class="sv-rp__kv"><dt>' + esc(r[0]) + '</dt><dd>' + val + '</dd></div>';
      }).join('');
    }

    /* Course picker */
    function loadCourses() {
      var tbody = qs('#svr-course-results');
      tbody.innerHTML = '<tr><td colspan="3" class="sv-rp__muted">Loading…</td></tr>';
      SVR.ajax('svr_enroll_courses_search', { search: state.courseSearch, paged: state.coursePage })
        .then(function (res) {
          state.coursePages = res.pages; state.coursePage = res.paged;
          qs('#svr-course-page-info').textContent = res.paged + ' of ' + res.pages + ' (' + res.total + ')';
          qs('#svr-course-prev').disabled = res.paged <= 1;
          qs('#svr-course-next').disabled = res.paged >= res.pages;
          if (!res.items.length) { tbody.innerHTML = '<tr><td colspan="3" class="sv-rp__muted">No courses found.</td></tr>'; return; }
          tbody.innerHTML = res.items.map(function (item, i) {
            return '<tr class="svr-picker-row"><td><strong>' + esc(item.title) + '</strong>'
              + (item.badge ? ' ' + badge(item.badge, item.type === 'bundle' ? 'purple' : 'blue') : '')
              + '</td><td>' + esc(item.price) + (item.price_regular ? ' <del>' + esc(item.price_regular) + '</del>' : '') + '</td>'
              + '<td><button type="button" class="sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm svr-picker-select" data-course-idx="' + i + '">Select</button></td></tr>';
          }).join('');
          qsa('[data-course-idx]', tbody).forEach(function (btn) {
            btn.addEventListener('click', function () {
              var item = res.items[Number(btn.getAttribute('data-course-idx'))];
              state.target = item.summary;
              qs('#svr-enroll-step1').hidden = true;
              qs('#svr-enroll-step2').hidden = false;
              renderSummary();
              renderSelected();
              SVR.closeModal('svr-course-picker');
            });
          });
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
    }
    qsa('[data-svr-open-modal="svr-course-picker"]').forEach(function (btn) {
      btn.addEventListener('click', function () { state.coursePage = 1; loadCourses(); });
    });
    var courseSearch = qs('#svr-course-search');
    if (courseSearch) courseSearch.addEventListener('input', debounce(function () {
      state.courseSearch = courseSearch.value.trim(); state.coursePage = 1; loadCourses();
    }, 300));
    qs('#svr-course-prev').addEventListener('click', function () { if (state.coursePage > 1) { state.coursePage--; loadCourses(); } });
    qs('#svr-course-next').addEventListener('click', function () { if (state.coursePage < state.coursePages) { state.coursePage++; loadCourses(); } });

    /* Student picker */
    function loadStudents() {
      var tbody = qs('#svr-student-results');
      tbody.innerHTML = '<tr><td colspan="2" class="sv-rp__muted">Loading…</td></tr>';
      SVR.ajax('svr_enroll_students_search', { search: state.studentSearch, paged: state.studentPage })
        .then(function (res) {
          state.studentPages = res.pages; state.studentPage = res.paged;
          qs('#svr-student-page-info').textContent = res.paged + ' of ' + res.pages + ' (' + res.total + ')';
          qs('#svr-student-prev').disabled = res.paged <= 1;
          qs('#svr-student-next').disabled = res.paged >= res.pages;
          if (!res.items.length) { tbody.innerHTML = '<tr><td colspan="2" class="sv-rp__muted">No students found.</td></tr>'; return; }
          tbody.innerHTML = res.items.map(function (s) {
            var checked = state.pickerChecked[s.id] || state.selected[s.id] ? ' checked' : '';
            return '<tr><td class="sv-rp__col-check"><input type="checkbox" class="svr-student-check" data-id="' + s.id + '" data-name="' + esc(s.name) + '" data-email="' + esc(s.email) + '"' + checked + '></td>'
              + '<td><span class="sv-rp__person">' + s.avatar + '<span><span class="sv-rp__person-name">' + esc(s.name) + '</span><span class="sv-rp__meta-line">' + esc(s.email) + '</span></span></span></td></tr>';
          }).join('');
          qsa('.svr-student-check', tbody).forEach(function (cb) {
            cb.addEventListener('change', function () {
              var id = cb.getAttribute('data-id');
              if (cb.checked) state.pickerChecked[id] = { id: id, name: cb.getAttribute('data-name'), email: cb.getAttribute('data-email') };
              else delete state.pickerChecked[id];
            });
          });
          qs('#svr-student-select-all').checked = false;
        }).catch(function (err) { SVR.toast(err.message, 'error'); });
    }
    qsa('[data-svr-open-modal="svr-student-picker"]').forEach(function (btn) {
      btn.addEventListener('click', function () { state.studentPage = 1; state.pickerChecked = {}; loadStudents(); });
    });
    var studentSearch = qs('#svr-student-search');
    if (studentSearch) studentSearch.addEventListener('input', debounce(function () {
      state.studentSearch = studentSearch.value.trim(); state.studentPage = 1; loadStudents();
    }, 300));
    qs('#svr-student-prev').addEventListener('click', function () { if (state.studentPage > 1) { state.studentPage--; loadStudents(); } });
    qs('#svr-student-next').addEventListener('click', function () { if (state.studentPage < state.studentPages) { state.studentPage++; loadStudents(); } });
    qs('#svr-student-select-all').addEventListener('change', function (e) {
      qsa('.svr-student-check').forEach(function (cb) {
        cb.checked = e.target.checked;
        cb.dispatchEvent(new Event('change'));
      });
    });
    qs('#svr-student-add').addEventListener('click', function () {
      Object.keys(state.pickerChecked).forEach(function (id) { state.selected[id] = state.pickerChecked[id]; });
      state.pickerChecked = {};
      renderSelected();
      SVR.closeModal('svr-student-picker');
    });

    /* CSV upload */
    var csvInput = qs('#svr-enroll-csv');
    if (csvInput) {
      csvInput.addEventListener('change', function () {
        var file = csvInput.files && csvInput.files[0];
        if (!file) return;
        var reader = new FileReader();
        reader.onload = function () {
          SVR.ajax('svr_enroll_csv_parse', { csv: String(reader.result || '') })
            .then(function (res) {
              (res.students || []).forEach(function (s) {
                if (s.exists && s.user_id) state.selected[s.user_id] = { id: s.user_id, name: s.name, email: s.email };
                else state.csvNew[s.email] = { email: s.email, name: s.name };
              });
              renderSelected();
              SVR.toast(res.message || 'CSV parsed.', 'success');
            }).catch(function (err) { SVR.toast(err.message, 'error'); });
        };
        reader.readAsText(file);
        csvInput.value = '';
      });
    }

    /* Enroll Now */
    enrollNowBtn.addEventListener('click', function () {
      if (!state.target) return;
      var csvList = Object.keys(state.csvNew).map(function (email) { return state.csvNew[email]; });
      enrollNowBtn.disabled = true;
      SVR.ajax('svr_enroll_now', {
        target_type: state.target.type,
        target_id: state.target.id,
        payment_status: qs('#svr-enroll-payment').value,
        student_ids: Object.keys(state.selected),
        csv_students: JSON.stringify(csvList)
      }).then(function (res) {
        SVR.toast(res.message || 'Enrolment complete.', 'success');
        var report = qs('#svr-enroll-report');
        report.innerHTML = '<div class="sv-rp__notice sv-rp__notice--success">' + esc(res.message || '')
          + (res.skipped && res.skipped.length ? '<br>Skipped: ' + esc(res.skipped.join(', ')) : '')
          + '<br><a class="sv-rp__link" href="' + esc(res.list_url || '') + '">View enrollments</a></div>';
        state.selected = {}; state.csvNew = {};
        renderSelected();
      }).catch(function (err) { SVR.toast(err.message, 'error'); })
        .finally(function () { refreshEnrollNow(); });
    });

    renderSelected();
  });
})();
