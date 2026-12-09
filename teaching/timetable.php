<?php
require_once __DIR__ . '/../lib/timetable.php';
require_once __DIR__ . '/../lib/layout.php';
require_school_staff();

$school_id = active_school_id();
$isAdmin = is_admin();
$me = user();
$tid = teaching_active_teacher_id();
$ready = tt_tables_ready();
$years = teaching_years();
$year = teaching_year((int)($_GET['year_id'] ?? 0));

/* ---------------- Select timetable ---------------- */

$group = isset($_GET['group']) ? (string)$_GET['group'] : ($isAdmin ? 'ordinary' : 'all');
if (!in_array($group, ['ordinary', 'advance', 'all'], true)) $group = $isAdmin ? 'ordinary' : 'all';

$status = isset($_GET['status']) ? (string)$_GET['status'] : 'Active';
if (!in_array($status, ['Active', 'Pending', 'Archived', 'all'], true)) $status = 'Active';
if (!$isAdmin) $status = 'Active';

$id = (int)($_GET['id'] ?? 0);
$tt = null;
if ($ready) {
    if ($id) {
        $tt = tt_load($id, $school_id);
        if ($tt && !$isAdmin && !tt_teacher_has($id, (int)$tid)) $tt = null;
    }
    if ($tt) {
        $year = teaching_year((int)$tt['academic_year_id']);
        $group = (string)$tt['group_level'];
        if (!$isAdmin) $status = 'Active';
        $id = (int)$tt['id'];
    } else {
        // Bila id iliyobainishwa, tafuta ratiba ya hivi karibuni iliyochapishwa
        // (Active) kati ya makundi yote, ili ratiba ya hivi karibuni ionekane.
        $lookupGroup = $group;
        if (!$id && !isset($_GET['group'])) $lookupGroup = 'all';
        $tt = tt_find_latest($school_id, (int)$year['id'], $lookupGroup, $status, $isAdmin ? 0 : (int)$tid);
        if (!$tt && $isAdmin && $status === 'Active') {
            $tt = tt_find_latest($school_id, (int)$year['id'], $lookupGroup, 'Pending', 0);
            if ($tt) $status = 'Pending';
        }
        if ($tt) {
            $id = (int)$tt['id'];
            $group = (string)$tt['group_level'];
        }
    }
    // tt_find_latest() returns the timetables row only; load entries/requirements.
    if ($tt && !array_key_exists('entries', $tt)) {
        $tt = tt_load((int)$tt['id'], $school_id);
    }
}

/* ---------------- Publish ---------------- */

if (is_post() && $isAdmin) {
    csrf_check();
    if (($_POST['action'] ?? '') === 'publish') {
        $pid = (int)($_POST['id'] ?? 0);
        if ($pid && tt_publish($pid, $school_id)) flash('success', 'Timetable published successfully.');
        else flash('danger', 'Could not publish the timetable. Make sure it exists.');
        redirect('teaching/timetable.php?id=' . $pid);
    }
    if (($_POST['action'] ?? '') === 'delete') {
        $did = (int)($_POST['id'] ?? 0);
        try {
            if ($did && tt_delete($did, $school_id)) flash('success', 'Timetable deleted successfully.');
            else flash('danger', 'Could not delete the timetable.');
        } catch (Exception $e) {
            flash('danger', $e->getMessage());
        }
        redirect('teaching/timetable.php');
    }
    if (($_POST['action'] ?? '') === 'regenerate') {
        $rid = (int)($_POST['id'] ?? 0);
        $res = $rid ? tt_regenerate($rid, $school_id) : ['ok' => false, 'message' => 'Timetable not found.', 'id' => 0];
        flash(!empty($res['ok']) ? 'success' : 'danger', (string)($res['message'] ?? 'Could not regenerate timetable.'));
        redirect('teaching/timetable.php?id=' . ($rid ?: (int)($res['id'] ?? 0)));
    }
}

/* ---------------- Filters ---------------- */

$classRows = [];
$subjectOptions = [];
$teacherOptions = [];
$streamOptions = [];
if ($tt) {
    $sql = 'SELECT DISTINCT c.* FROM timetable_entries e JOIN classes c ON c.id = e.class_id WHERE e.timetable_id = ?';
    $p = [$id];
    if (!$isAdmin) { $sql .= ' AND e.teacher_id = ?'; $p[] = (int)$tid; }
    $classRows = q_all($sql . ' ORDER BY c.sort_order, c.id', $p);

    $sql = 'SELECT DISTINCT s.id, s.name FROM timetable_entries e JOIN subjects s ON s.id = e.subject_id WHERE e.timetable_id = ?';
    $p = [$id];
    if (!$isAdmin) { $sql .= ' AND e.teacher_id = ?'; $p[] = (int)$tid; }
    $subjectOptions = q_all($sql . ' ORDER BY s.name', $p);

    $teacherOptions = [];

    if (tt_streams_installed()) {
        $sql = "SELECT DISTINCT e.stream FROM timetable_entries e WHERE e.timetable_id = ? AND e.stream <> ''";
        $p = [$id];
        if (!$isAdmin) { $sql .= ' AND e.teacher_id = ?'; $p[] = (int)$tid; }
        $streamOptions = q_all($sql . ' ORDER BY e.stream', $p);
    }
}

$allowedClassIds = array_map('intval', array_column($classRows, 'id'));
$class_id = (int)($_GET['class_id'] ?? 0);
if ($class_id && !in_array($class_id, $allowedClassIds, true)) $class_id = 0;

$subject_id = (int)($_GET['subject_id'] ?? 0);
$allowedSubjectIds = array_map('intval', array_column($subjectOptions, 'id'));
if ($subject_id && !in_array($subject_id, $allowedSubjectIds, true)) $subject_id = 0;

$teacher_id = $isAdmin ? 0 : (int)$tid;

$stream = trim((string)($_GET['stream'] ?? ''));
$allowedStreams = array_map('strval', array_column($streamOptions, 'stream'));
if ($stream !== '' && !in_array($stream, $allowedStreams, true)) $stream = '';

$display_classes = $classRows;
if ($class_id) {
    $display_classes = array_values(array_filter($classRows, function ($c) use ($class_id) {
        return (int)$c['id'] === $class_id;
    }));
}

$matrix = $tt
    ? tt_build_matrix($tt, $display_classes, ['subject_id' => $subject_id, 'teacher_id' => $teacher_id, 'stream' => $stream])
    : ['columns' => [], 'rows' => [], 'total_rows' => 0, 'stats' => [], 'filtered' => false];

/* ---------------- Names and metadata ---------------- */

$teacherName = '';
if ($teacher_id) {
    foreach ($teacherOptions as $t) if ((int)$t['id'] === $teacher_id) $teacherName = (string)$t['full_name'];
}
$subjectName = '';
if ($subject_id) {
    foreach ($subjectOptions as $s) if ((int)$s['id'] === $subject_id) $subjectName = (string)$s['name'];
}
$className = '';
if ($class_id) {
    foreach ($classRows as $c) if ((int)$c['id'] === $class_id) $className = (string)$c['name'];
}

$title = 'GENERAL TEACHING TIMETABLE';
if (!$isAdmin) $title = 'MY TEACHING TIMETABLE';
elseif ($teacher_id && $teacherName !== '') $title = 'TEACHER TIMETABLE: ' . strtoupper($teacherName);
elseif ($className !== '') $title = 'CLASS TIMETABLE: ' . strtoupper(trim($className . ($stream !== '' ? ' ' . $stream : '')));

// Kichwa cha nyaraka: mstari wa ziada huonekana tu kama kuna filter.
$metaBits = [];
if ($subject_id && $subjectName !== '') $metaBits[] = 'SUBJECT: ' . strtoupper($subjectName);
if ($teacher_id && $teacherName !== '') $metaBits[] = 'TEACHER: ' . strtoupper($teacherName);
if ($stream !== '') $metaBits[] = 'STREAM: ' . strtoupper($stream);
$meta = implode('   |   ', $metaBits);

$filterParams = [
    'year_id' => (int)$year['id'],
    'group' => $group,
    'status' => $status,
    'class_id' => $class_id,
    'subject_id' => $subject_id,
    'teacher_id' => $teacher_id,
    'stream' => $stream,
];
if ($id) $filterParams['id'] = $id;

/* ---------------- Export ---------------- */

if (($ready && $tt && ($_GET['action'] ?? '') === 'export') && !empty($matrix['rows'])) {
    $format = (string)($_GET['format'] ?? 'xlsx');
    $parts = ['timetable', $group];
    if ($teacher_id) $parts[] = 'teacher_' . $teacher_id;
    elseif ($class_id) $parts[] = 'class_' . $class_id;
    else $parts[] = 'school';
    if ($subject_id) $parts[] = 'subject_' . $subject_id;
    if ($stream !== '') $parts[] = 'stream_' . preg_replace('/[^A-Za-z0-9]+/', '', $stream);
    $parts[] = date('Ymd');
    $fname = implode('_', $parts);

    $sc = active_school();
    $schoolName = tt_school_title($sc['name'] ?? system_name());

    if ($format === 'pdf_a4') tt_send_pdf($fname, $title, $meta, $matrix, 'A4', $schoolName);
    elseif ($format === 'pdf_a3') tt_send_pdf($fname, $title, $meta, $matrix, 'A3', $schoolName);
    else tt_send_xlsx($fname, $title, $meta, $matrix, 'A3', $schoolName);
}

$statusLabels = ['Active' => 'Published', 'Pending' => 'Unpublished', 'Archived' => 'Archived', 'all' => 'All'];
$exportBase = array_merge($filterParams, ['action' => 'export']);

$ttList = $ready ? tt_list($school_id, 0, 'all', 'all') : [];
$scForName = active_school();
$schoolNameForList = tt_school_title($scForName ? $scForName['name'] : system_name());

layout_start('General Teaching Timetable', 'teach');
teaching_nav('timetable');
?>

<?php if (!$ready): ?>
<div class="alert alert-warning">
  <b>Note:</b> the timetable tables are not installed. The administrator (admin) should import
  <code>database/migration_teaching.sql</code> in phpMyAdmin, then timetables can be saved.
</div>
<?php endif; ?>

<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3 d-print-none">
  <div>
    <h5 class="fw-bold mb-1"><i class="bi bi-calendar3-week"></i> General Teaching Timetable</h5>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <?php if ($isAdmin): ?>
      <a class="btn btn-sm btn-outline-primary" href="<?php echo h(url('teaching/timetable_new.php?year_id=' . (int)$year['id'] . '&group=' . urlencode($group === 'all' ? 'ordinary' : $group))); ?>">
        <i class="bi bi-calendar-plus"></i> Create Timetable
      </a>
    <?php endif; ?>
    <?php if ($isAdmin && $tt): ?>
      <form method="post" class="m-0">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="regenerate">
        <input type="hidden" name="id" value="<?php echo (int)$tt['id']; ?>">
        <button type="submit" class="btn btn-sm btn-outline-primary fw-bold" title="Regenerate" aria-label="Regenerate"><i class="bi bi-arrow-repeat"></i></button>
      </form>
      <form method="post" class="m-0" id="ttPublishForm" onsubmit="return ttConfirmPublish(event)">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="publish">
        <input type="hidden" name="id" value="<?php echo (int)$tt['id']; ?>">
        <button type="button" class="btn btn-sm btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#ttPublishModal" title="<?php echo (($tt['status'] ?? '') === 'Active') ? 'Republish' : 'Publish'; ?>" aria-label="<?php echo (($tt['status'] ?? '') === 'Active') ? 'Republish' : 'Publish'; ?>">
          <i class="bi bi-calendar-check"></i>
        </button>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php if (!$tt): ?>
  <div class="alert alert-info">
    <?php if (!$isAdmin): ?>
      There is no published timetable for you at the moment. Contact the head of school.
    <?php elseif (!$ready): ?>
      Timetables could not be loaded because the tables are not installed.
    <?php else: ?>
      No timetable has been created for year <b><?php echo h($year['name'] ?? ''); ?></b> and group <b><?php echo h(tt_group_label($group)); ?></b>.
      Click <a href="<?php echo h(url('teaching/timetable_new.php?year_id=' . (int)$year['id'] . '&group=' . urlencode($group === 'all' ? 'ordinary' : $group))); ?>">Create Timetable</a> to create a new timetable.
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($ready): ?>
<div class="card shadow-sm mt-3 d-print-none">
  <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2">
    <span class="fw-bold"><i class="bi bi-list-ul"></i> Created timetables</span>
    <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
      <select id="ttFilterYear" class="form-select form-select-sm" style="width:auto;min-width:120px">
        <option value="">All years</option>
        <?php foreach ($years as $y): ?>
          <option value="<?php echo (int)$y['id']; ?>"<?php echo (int)$year['id'] === (int)$y['id'] ? ' selected' : ''; ?>><?php echo h($y['name']); ?></option>
        <?php endforeach; ?>
      </select>
      <select id="ttFilterGroup" class="form-select form-select-sm" style="width:auto;min-width:140px">
        <option value="">All groups</option>
        <?php foreach (tt_groups() as $g => $label): ?>
          <option value="<?php echo h($g); ?>"><?php echo h($label); ?></option>
        <?php endforeach; ?>
      </select>
      <select id="ttFilterStatus" class="form-select form-select-sm" style="width:auto;min-width:120px">
        <option value="">All statuses</option>
        <option value="Active">Published</option>
        <option value="Pending">On progress</option>
        <option value="Archived">Archived</option>
      </select>
      <input id="ttFilterSearch" type="search" class="form-control form-control-sm" placeholder="Search..." style="width:160px">
    </div>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0" id="ttListTable">
        <thead class="table-light">
          <tr>
            <th style="width:50px">#</th>
            <th>Timetable name</th>
            <th>Level / Group</th>
            <th>Start time</th>
            <th>End time</th>
            <th>Status</th>
            <th class="text-end" style="width:160px">Actions</th>
          </tr>
        </thead>
        <tbody id="ttListBody">
          <?php if (!$ttList): ?>
            <tr class="tt-empty"><td colspan="7" class="text-center text-muted py-3">No timetables created yet.</td></tr>
          <?php else: foreach ($ttList as $t): ?>
            <?php
              $ttCreated = !empty($t['created_at']) ? strtotime($t['created_at']) : time();
              $ttMonthYear = date('F Y', $ttCreated);
              $ttSchoolSentence = ucfirst(strtolower((string)$schoolNameForList));
              $ttDisplayName = $ttSchoolSentence . ', ' . date('d M Y', $ttCreated);
            ?>
            <tr class="tt-row"
                data-year="<?php echo (int)$t['academic_year_id']; ?>"
                data-group="<?php echo h((string)$t['group_level']); ?>"
                data-status="<?php echo h((string)$t['status']); ?>"
                data-name="<?php echo h(strtolower($ttDisplayName)); ?>">
              <td class="text-muted tt-idx"></td>
              <td class="fw-semibold"><?php echo h($ttDisplayName); ?></td>
              <td><?php echo h(tt_group_label((string)$t['group_level'])); ?></td>
              <td><?php echo h(substr((string)$t['start_time'], 0, 5)); ?></td>
              <td><?php echo h(substr((string)$t['end_time'], 0, 5)); ?></td>
              <td>
                <?php if ($t['status'] === 'Active'): ?>
                  <span class="text-success" title="Published"><i class="bi bi-check-circle-fill fs-5"></i></span>
                <?php elseif ($t['status'] === 'Pending'): ?>
                  <span class="text-warning" title="On progress"><i class="bi bi-hourglass-split fs-5"></i></span>
                <?php else: ?>
                  <span class="text-secondary" title="<?php echo h($t['status']); ?>"><i class="bi bi-archive fs-5"></i></span>
                <?php endif; ?>
              </td>
              <td class="text-end">
                <a class="btn btn-sm btn-outline-primary" href="<?php echo h(url('teaching/timetable_new.php?year_id=' . (int)$t['academic_year_id'] . '&group=' . urlencode((string)$t['group_level']) . '&created=' . (int)$t['id'])); ?>" title="View"><i class="bi bi-eye"></i> View</a>
                <?php if ($isAdmin): ?>
                  <form method="post" class="d-inline" onsubmit="return ttConfirmDelete(event)">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?php echo (int)$t['id']; ?>">
                    <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash3"></i></button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card-footer bg-white">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <span class="small text-muted" id="ttPageInfo"></span>
    </div>
    <div class="d-flex justify-content-center mt-2" id="ttPagination"></div>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="ttPublishModal" tabindex="-1" aria-labelledby="ttPublishModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="ttPublishModalLabel">Publish timetable</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        Publish this timetable? Any other timetable for this group will be archived.
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-warning fw-bold" onclick="ttDoPublish()">Publish</button>
      </div>
    </div>
  </div>
</div>
<div class="modal fade" id="ttDeleteModal" tabindex="-1" aria-labelledby="ttDeleteModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="ttDeleteModalLabel">Delete timetable</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        Are you sure you want to delete this timetable? This action cannot be undone.
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger fw-bold" onclick="ttDoDelete()">Delete</button>
      </div>
    </div>
  </div>
</div>
<script>
  var ttPendingPublishForm = null;
  var ttPendingDeleteForm = null;
  function ttConfirmPublish(e) {
    e.preventDefault();
    ttPendingPublishForm = e.target;
    var m = new bootstrap.Modal(document.getElementById('ttPublishModal'));
    m.show();
    return false;
  }
  function ttDoPublish() {
    var modalEl = document.getElementById('ttPublishModal');
    var inst = bootstrap.Modal.getInstance(modalEl);
    if (inst) inst.hide();
    var f = ttPendingPublishForm || document.getElementById('ttPublishForm');
    if (f) f.submit();
  }
  function ttConfirmDelete(e) {
    e.preventDefault();
    ttPendingDeleteForm = e.target;
    var m = new bootstrap.Modal(document.getElementById('ttDeleteModal'));
    m.show();
    return false;
  }
  function ttDoDelete() {
    var modalEl = document.getElementById('ttDeleteModal');
    var inst = bootstrap.Modal.getInstance(modalEl);
    if (inst) inst.hide();
    if (ttPendingDeleteForm) ttPendingDeleteForm.submit();
  }
</script>
<script>
(function () {
  var PER_PAGE = 10;
  var body = document.getElementById('ttListBody');
  if (!body) return;
  var rows = Array.prototype.slice.call(body.querySelectorAll('.tt-row'));
  var yearSel = document.getElementById('ttFilterYear');
  var groupSel = document.getElementById('ttFilterGroup');
  var statusSel = document.getElementById('ttFilterStatus');
  var searchInput = document.getElementById('ttFilterSearch');
  var info = document.getElementById('ttPageInfo');
  var pag = document.getElementById('ttPagination');
  var currentPage = 1;

  function filtered() {
    var y = yearSel ? yearSel.value : '';
    var g = groupSel ? groupSel.value : '';
    var s = statusSel ? statusSel.value : '';
    var q = (searchInput ? searchInput.value : '').toLowerCase().trim();
    return rows.filter(function (r) {
      if (y && r.dataset.year !== y) return false;
      if (g && r.dataset.group !== g) return false;
      if (s && r.dataset.status !== s) return false;
      if (q && (r.dataset.name || '').indexOf(q) === -1) return false;
      return true;
    });
  }

  function render() {
    var list = filtered();
    var total = list.length;
    var pages = Math.max(1, Math.ceil(total / PER_PAGE));
    if (currentPage > pages) currentPage = pages;
    var start = (currentPage - 1) * PER_PAGE;
    var end = start + PER_PAGE;
    rows.forEach(function (r) { r.style.display = 'none'; });
    list.slice(start, end).forEach(function (r, i) {
      r.style.display = '';
      var idx = r.querySelector('.tt-idx');
      if (idx) idx.textContent = (start + i + 1);
    });
    // empty row handling
    var empty = body.querySelector('.tt-empty');
    if (empty) empty.style.display = (total === 0) ? '' : 'none';

    if (info) info.textContent = total ? ('Showing ' + (start + 1) + '-' + Math.min(end, total) + ' of ' + total) : 'No results';
    if (pag) {
      pag.innerHTML = '';
      if (pages <= 1) return;
      var nav = document.createElement('nav');
      var ul = document.createElement('ul');
      ul.className = 'pagination pagination-sm mb-0 justify-content-center';
      function li(label, page, disabled, active) {
        var l = document.createElement('li');
        l.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
        var a = document.createElement('a');
        a.className = 'page-link';
        a.href = '#';
        a.textContent = label;
        a.addEventListener('click', function (e) {
          e.preventDefault();
          if (disabled) return;
          currentPage = page;
          render();
        });
        l.appendChild(a);
        return l;
      }
      ul.appendChild(li('Prev', currentPage - 1, currentPage === 1, false));
      for (var p = 1; p <= pages; p++) {
        if (pages > 7 && Math.abs(p - currentPage) > 2 && p !== 1 && p !== pages) continue;
        ul.appendChild(li(String(p), p, false, p === currentPage));
      }
      ul.appendChild(li('Next', currentPage + 1, currentPage === pages, false));
      nav.appendChild(ul);
      pag.appendChild(nav);
    }
  }

  [yearSel, groupSel, statusSel].forEach(function (el) {
    if (el) el.addEventListener('change', function () { currentPage = 1; render(); });
  });
  if (searchInput) searchInput.addEventListener('input', function () { currentPage = 1; render(); });
  render();
})();
</script>
<?php layout_end(); ?>
