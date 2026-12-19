<?php
require_once __DIR__ . '/../lib/scheme_documents.php';
require_once __DIR__ . '/../lib/layout.php';
require_super();

$action = (string)($_GET['action'] ?? 'list');
$id = (int)($_GET['id'] ?? 0);

if (is_post()) {
    csrf_check();
    $pa = (string)($_POST['action'] ?? '');
    if ($pa === 'delete') {
        sd_delete((int)($_POST['id'] ?? 0));
        flash('success', 'Document deleted.');
        redirect('super/scheme_works.php');
    }
    if ($pa === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $year = trim((string)($_POST['year_label'] ?? ''));
        $form = trim((string)($_POST['form_label'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        if ($id > 0) {
            $subject = (int)($_POST['subject_id'] ?? 0);
            if ($year === '' || $form === '' || $subject <= 0) {
                flash('danger', 'Year, form and subject are required.');
                redirect('super/scheme_works.php?action=edit&id=' . $id);
            }
            list($ok, $err) = sd_update($id, $_FILES['file'] ?? [], $year, $form, $subject, $title);
            if (!$ok) flash('danger', $err ?: 'Update failed.');
            else flash('success', 'Document updated.');
        } else {
            if ($year === '' || $form === '') {
                flash('danger', 'Year and form are required.');
                redirect('super/scheme_works.php?action=add');
            }
            $items = [];
            $subjectIds = $_POST['subject_id'] ?? [];
            if (!is_array($subjectIds)) $subjectIds = [$subjectIds];
            $hasDocFiles = isset($_FILES['docfile']) && is_array($_FILES['docfile']['name'] ?? null);
            $max = $hasDocFiles ? count($_FILES['docfile']['name']) : count($subjectIds);
            for ($i = 0; $i < $max; $i++) {
                $sid = (int)($subjectIds[$i] ?? 0);
                $f = null;
                if ($hasDocFiles) {
                    $errCode = (int)($_FILES['docfile']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($errCode === UPLOAD_ERR_NO_FILE && $sid <= 0) continue;
                    $f = [
                        'name' => $_FILES['docfile']['name'][$i] ?? '',
                        'type' => $_FILES['docfile']['type'][$i] ?? '',
                        'tmp_name' => $_FILES['docfile']['tmp_name'][$i] ?? '',
                        'error' => $errCode,
                        'size' => (int)($_FILES['docfile']['size'][$i] ?? 0),
                    ];
                }
                // Backward compat: single subject_id + files[] / file
                if (!$f && isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $f = $_FILES['file'];
                }
                if ($f) $items[] = ['subject_id' => $sid, 'file' => $f];
            }
            // Backward compat for old multi-file same-subject form
            if (!$items && isset($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
                $subject = (int)($subjectIds[0] ?? 0);
                $count = count($_FILES['files']['name']);
                for ($i = 0; $i < $count; $i++) {
                    $errCode = (int)($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($errCode === UPLOAD_ERR_NO_FILE) continue;
                    $items[] = ['subject_id' => $subject, 'file' => [
                        'name' => $_FILES['files']['name'][$i] ?? '',
                        'type' => $_FILES['files']['type'][$i] ?? '',
                        'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '',
                        'error' => $errCode,
                        'size' => (int)($_FILES['files']['size'][$i] ?? 0),
                    ]];
                }
            }
            if (!$items) {
                flash('danger', 'Choose at least one subject and file to upload.');
                redirect('super/scheme_works.php?action=add');
            }
            $okCount = 0; $errs = [];
            foreach ($items as $it) {
                $sid = (int)$it['subject_id'];
                $f = $it['file'];
                $fname = basename((string)($f['name'] ?? 'file'));
                if ($sid <= 0) { $errs[] = $fname . ': select a subject.'; continue; }
                $docTitle = $title;
                if ($docTitle === '' && count($items) > 1) {
                    $base = pathinfo((string)($f['name'] ?? ''), PATHINFO_FILENAME);
                    $base = trim(preg_replace('/[_\-]+/', ' ', $base));
                    $docTitle = $base;
                }
                list($ok, $err) = sd_upload($f, $year, $form, $sid, $docTitle);
                if ($ok) $okCount++; else $errs[] = $fname . ': ' . ($err ?: 'Upload failed.');
            }
            if ($okCount > 0 && !$errs) {
                flash('success', $okCount === 1 ? 'Document uploaded.' : $okCount . ' documents uploaded.');
            } elseif ($okCount > 0 && $errs) {
                flash('warning', $okCount . ' document(s) uploaded, but some failed: ' . implode(' | ', $errs));
            } else {
                flash('danger', implode(' | ', $errs) ?: 'Upload failed.');
            }
        }
        redirect('super/scheme_works.php');
    }
}

if ($action === 'edit' && $id > 0) {
    $doc = sd_get($id);
    if (!$doc) { flash('danger', 'Document not found.'); redirect('super/scheme_works.php'); }
    $subjects = q_all('SELECT id, name, level FROM subjects ORDER BY name');
    $forms = ['Form I','Form II','Form III','Form IV','Form V','Form VI'];

    layout_start('Schemes of Work', 'schemeworks');
?><div class="mb-3 d-flex align-items-center gap-2 small"><a class="text-decoration-none" href="<?php echo h(url('super/academic_resources.php')); ?>"><i class="bi bi-arrow-left me-1"></i>Back</a><span class="text-muted">|</span><span class="fw-semibold text-dark">Schemes of Work</span></div><?php
    ?>
    <div class="card shadow-sm">
      <div class="card-body">
        <h5 class="fw-bold mb-3">Edit Scheme of Work</h5>
        <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end flex-nowrap">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?php echo (int)$doc['id']; ?>">
          <div class="col-auto" style="width:120px;">
            <label class="form-label small fw-bold">Year</label>
            <select name="year_label" class="form-select form-select-sm" required>
              <?php
                $curY = (string)date('Y');
                try { $ay = q_one("SELECT name FROM academic_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1"); if ($ay && !empty($ay['name'])) $curY = trim((string)$ay['name']); } catch (Exception $e) {}
                $curYMatch = preg_match('/^\d{4}$/', $curY) ? $curY : (string)date('Y');
                for ($y = 1990; $y <= 2100; $y++): $yv = (string)$y; ?>
                <option value="<?php echo $yv; ?>"<?php echo ($curYMatch === $yv ? ' selected' : ''); ?>><?php echo $yv; ?></option>
              <?php endfor; if ($curY !== '' && !preg_match('/^\d{4}$/', $curY)): ?>
                <option value="<?php echo h($curY); ?>" selected><?php echo h($curY); ?></option>
              <?php endif; ?>
            </select>
          </div>
          <div class="col-auto" style="width:150px;">
            <label class="form-label small fw-bold">Form</label>
            <select name="form_label" class="form-select form-select-sm" required id="swForm">
              <?php foreach ($forms as $f) echo '<option value="' . h($f) . '"' . ($doc['form_label'] === $f ? ' selected' : '') . '>' . h($f) . '</option>'; ?>
            </select>
          </div>
          <div class="col">
            <label class="form-label small fw-bold">Subject</label>
            <select name="subject_id" class="form-select form-select-sm" required id="swSubject">
              <option value="">Select subject</option>
              <?php foreach ($subjects as $s) echo '<option value="' . (int)$s['id'] . '" data-level="' . h((string)$s['level']) . '"' . ((int)$doc['subject_id'] === (int)$s['id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>'; ?>
            </select>
          </div>

          <div class="col">
            <label class="form-label small fw-bold">Replace file (optional)</label>
            <input type="file" name="file" class="form-control form-control-sm">
            <div class="form-text">A file is already uploaded. Choose another file to replace it.</div>
          </div>
          <div class="col-auto d-flex gap-2 align-items-end pb-1 flex-shrink-0"><button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-upload me-1"></i>Save</button> <a href="<?php echo h(url('super/scheme_works.php')); ?>" class="btn btn-outline-secondary btn-sm">Cancel</a></div>
        </form>
      </div>
    </div>
    <script>
    (function(){
      var formSel = document.getElementById('swForm');
      var subjSel = document.getElementById('swSubject');
      var schoolSel = document.getElementById('swSchool');
      var regionEl = document.getElementById('swRegion');
      var districtEl = document.getElementById('swDistrict');
      var schoolNameEl = document.getElementById('swSchoolName');
      var teacherEl = document.getElementById('swTeacher');
      var teacherMap = <?php echo json_encode($teacherBySchoolSubject, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
      if(!formSel || !subjSel) return;
      function levelForForm(v){
        v = (v||'').trim();
        if (v === 'Form V' || v === 'Form VI') return 'A';
        return 'O';
      }
      function filter(){
        var lvl = levelForForm(formSel.value);
        Array.prototype.slice.call(subjSel.options).forEach(function(o){
          if (o.value === '') { o.hidden = false; return; }
          var ol = (o.getAttribute('data-level')||'').toUpperCase();
          var show = (ol === lvl) || (ol === 'B');
          o.hidden = !show;
        });
      }
      function fillSchool(){
        var opt = schoolSel && schoolSel.options[schoolSel.selectedIndex];
        if (regionEl) regionEl.value = opt ? (opt.getAttribute('data-region') || '') : '';
        if (districtEl) districtEl.value = opt ? (opt.getAttribute('data-district') || '') : '';
        if (schoolNameEl) schoolNameEl.value = opt ? (opt.getAttribute('data-name') || '') : '';
        fillTeacher();
      }
      function fillTeacher(){
        var schoolId = schoolSel ? schoolSel.value : '';
        var subjectId = subjSel ? subjSel.value : '';
        var name = (schoolId && subjectId && teacherMap[schoolId + '|' + subjectId]) ? teacherMap[schoolId + '|' + subjectId] : '';
        if (teacherEl) teacherEl.value = name ? String(name).toUpperCase() : '';
      }
      formSel.addEventListener('change', filter);
      if (schoolSel) schoolSel.addEventListener('change', fillSchool);
      if (subjSel) subjSel.addEventListener('change', fillTeacher);
      filter();
      fillSchool();
    })();
    </script>
    <?php
    layout_end();
    exit;
}

if ($action === 'add') {
    $subjects = q_all('SELECT id, name, level FROM subjects ORDER BY name');
    $forms = ['Form I','Form II','Form III','Form IV','Form V','Form VI'];

    layout_start('Schemes of Work', 'schemeworks');
    ?>
    <div class="card shadow-sm">
      <div class="card-body">
        <h5 class="fw-bold mb-2">Upload Scheme of Work</h5>
        <p class="text-muted small mb-3">Chagua year na form, kisha chagua faili nyingi mara moja. Baada ya faili kuingia, chagua somo kwa kila document.</p>
        <form method="post" enctype="multipart/form-data" id="swBulkForm">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="action" value="save">
          <div class="row g-2 mb-3">
            <div class="col-auto" style="width:140px;">
              <label class="form-label small fw-bold">Year</label>
              <select name="year_label" class="form-select form-select-sm" required>
                <?php
                  $curY = (string)date('Y');
                  try { $ay = q_one("SELECT name FROM academic_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1"); if ($ay && !empty($ay['name'])) $curY = trim((string)$ay['name']); } catch (Exception $e) {}
                  $curYMatch = preg_match('/^\d{4}$/', $curY) ? $curY : (string)date('Y');
                  for ($y = 1990; $y <= 2100; $y++): $yv = (string)$y; ?>
                  <option value="<?php echo $yv; ?>"<?php echo ($curYMatch === $yv ? ' selected' : ''); ?>><?php echo $yv; ?></option>
                <?php endfor; if ($curY !== '' && !preg_match('/^\d{4}$/', $curY)): ?>
                  <option value="<?php echo h($curY); ?>" selected><?php echo h($curY); ?></option>
                <?php endif; ?>
              </select>
            </div>
            <div class="col-auto" style="width:170px;">
              <label class="form-label small fw-bold">Form</label>
              <select name="form_label" class="form-select form-select-sm" required id="swForm">
                <?php foreach ($forms as $f) echo '<option value="' . h($f) . '">' . h($f) . '</option>'; ?>
              </select>
            </div>
            <div class="col-md-5">
              <label class="form-label small fw-bold">Scheme files (multiple)</label>
              <input type="file" id="swPickFiles" class="form-control form-control-sm" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx" multiple>
              <div class="form-text">Chagua faili nyingi, kisha weka somo kwa kila faili hapa chini.</div>
            </div>
          </div>

          <div id="swAssignWrap" class="d-none">
            <div class="d-flex align-items-center justify-content-between mb-2">
              <div class="small fw-bold text-dark"><i class="bi bi-list-check me-1"></i>Assign subject to each document</div>
              <div class="small text-muted"><span id="swFileCount">0</span> file(s)</div>
            </div>
            <div class="table-responsive">
              <table class="table table-sm align-middle mb-2">
                <thead class="table-light">
                  <tr><th style="width:38%">Document</th><th>Subject</th><th style="width:60px"></th></tr>
                </thead>
                <tbody id="swRowsBody"></tbody>
              </table>
            </div>
          </div>

          <div id="swEmptyHint" class="alert alert-light border small mb-3">
            <i class="bi bi-info-circle me-1"></i>Hakuna faili lililochaguliwa bado.
          </div>

          <div class="d-flex flex-wrap gap-2 align-items-center">
            <button type="button" class="btn btn-outline-primary btn-sm" id="swAddRow"><i class="bi bi-plus-lg me-1"></i>Add file row</button>
            <div class="ms-auto d-flex gap-2">
              <button type="submit" class="btn btn-primary btn-sm" id="swSubmitBtn" disabled><i class="bi bi-upload me-1"></i>Upload all</button>
              <a href="<?php echo h(url('super/scheme_works.php')); ?>" class="btn btn-outline-secondary btn-sm">Cancel</a>
            </div>
          </div>
        </form>
      </div>
    </div>
    <script>
    (function(){
      var formSel = document.getElementById('swForm');
      var body = document.getElementById('swRowsBody');
      var addBtn = document.getElementById('swAddRow');
      var pick = document.getElementById('swPickFiles');
      var wrap = document.getElementById('swAssignWrap');
      var hint = document.getElementById('swEmptyHint');
      var countEl = document.getElementById('swFileCount');
      var submitBtn = document.getElementById('swSubmitBtn');
      if(!formSel || !body) return;

      var subjectOptions = <?php
        $opts = [['v'=>'','n'=>'Select subject','l'=>'']];
        foreach ($subjects as $s) $opts[] = ['v'=>(int)$s['id'], 'n'=>(string)$s['name'], 'l'=>(string)$s['level']];
        echo json_encode($opts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
      ?>;

      function levelForForm(v){
        v = (v||'').trim();
        if (v === 'Form V' || v === 'Form VI') return 'A';
        return 'O';
      }
      function buildSubjectSelect(){
        var sel = document.createElement('select');
        sel.name = 'subject_id[]';
        sel.className = 'form-select form-select-sm sw-subject';
        sel.required = true;
        subjectOptions.forEach(function(o){
          var op = document.createElement('option');
          op.value = o.v === '' ? '' : String(o.v);
          op.textContent = o.n;
          if (o.l) op.setAttribute('data-level', o.l);
          sel.appendChild(op);
        });
        return sel;
      }
      function filterOne(sel){
        var lvl = levelForForm(formSel.value);
        Array.prototype.slice.call(sel.options).forEach(function(o){
          if (o.value === '') { o.hidden = false; return; }
          var ol = (o.getAttribute('data-level')||'').toUpperCase();
          var show = (ol === lvl) || (ol === 'B');
          o.hidden = !show;
          if (!show && o.selected) sel.value = '';
        });
      }
      function filterAll(){
        Array.prototype.slice.call(body.querySelectorAll('.sw-subject')).forEach(filterOne);
      }
      function refreshState(){
        var rows = body.querySelectorAll('.sw-row');
        var n = rows.length;
        if (countEl) countEl.textContent = n;
        if (wrap) wrap.classList.toggle('d-none', n === 0);
        if (hint) hint.classList.toggle('d-none', n > 0);
        if (submitBtn) submitBtn.disabled = n === 0;
      }
      function makeRow(file){
        var tr = document.createElement('tr');
        tr.className = 'sw-row';

        var tdFile = document.createElement('td');
        var name = document.createElement('div');
        name.className = 'small fw-semibold text-dark text-break';
        name.textContent = file ? file.name : '';
        var meta = document.createElement('div');
        meta.className = 'small text-muted';
        meta.textContent = file ? (Math.max(1, Math.round(file.size/1024)) + ' KB') : 'Choose a file';
        var inp = document.createElement('input');
        inp.type = 'file';
        inp.name = 'docfile[]';
        inp.className = file ? 'd-none' : 'form-control form-control-sm mt-1';
        inp.required = true;
        if (file) {
          try {
            var dt = new DataTransfer();
            dt.items.add(file);
            inp.files = dt.files;
          } catch (e) {
            // Fallback: leave a visible picker if DataTransfer is unavailable.
            inp.className = 'form-control form-control-sm mt-1';
          }
        }
        tdFile.appendChild(name);
        tdFile.appendChild(meta);
        tdFile.appendChild(inp);

        var tdSub = document.createElement('td');
        var sel = buildSubjectSelect();
        tdSub.appendChild(sel);

        var tdAct = document.createElement('td');
        tdAct.className = 'text-end';
        tdAct.innerHTML = '<button type="button" class="btn btn-outline-danger btn-sm sw-remove" title="Remove row"><i class="bi bi-x-lg"></i></button>';

        tr.appendChild(tdFile);
        tr.appendChild(tdSub);
        tr.appendChild(tdAct);
        filterOne(sel);
        return tr;
      }

      if (pick) pick.addEventListener('change', function(){
        var files = Array.prototype.slice.call(pick.files || []);
        if (!files.length) return;
        files.forEach(function(f){ body.appendChild(makeRow(f)); });
        pick.value = '';
        refreshState();
      });

      if (addBtn) addBtn.addEventListener('click', function(){
        body.appendChild(makeRow(null));
        refreshState();
      });

      body.addEventListener('click', function(e){
        var btn = e.target.closest ? e.target.closest('.sw-remove') : null;
        if (!btn) return;
        var row = btn.closest('.sw-row');
        if (row) row.remove();
        refreshState();
      });

      body.addEventListener('change', function(e){
        var inp = e.target;
        if (!inp || inp.type !== 'file' || inp.name !== 'docfile[]') return;
        var row = inp.closest('.sw-row');
        if (!row || !inp.files || !inp.files[0]) return;
        var name = row.querySelector('.small.fw-semibold');
        var meta = row.querySelector('.small.text-muted');
        if (name) name.textContent = inp.files[0].name;
        if (meta) meta.textContent = Math.max(1, Math.round(inp.files[0].size/1024)) + ' KB';
      });

      formSel.addEventListener('change', filterAll);
      refreshState();
    })();
    </script>
    <?php
    layout_end();
    exit;
}

$yearFilter = trim((string)($_GET['year'] ?? ''));
$formFilter = trim((string)($_GET['form'] ?? ''));
$subjectFilter = (int)($_GET['subject'] ?? 0);
$docs = sd_list($yearFilter, $formFilter, $subjectFilter);
$forms = sd_forms();
if (!$forms) $forms = ['Form I','Form II','Form III','Form IV'];
$subjects = q_all('SELECT id, name FROM subjects ORDER BY name');
$years = sd_years();
if (!$years) $years = [date('Y')];

layout_start('Schemes of Work', 'schemeworks');
?>
<style>.sw-tbl th,.sw-tbl td{vertical-align:middle;white-space:nowrap}</style>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
  <h5 class="fw-bold mb-0"><i class="bi bi-journal-text"></i> Schemes of Work</h5>
  <a href="<?php echo h(url('super/scheme_works.php?action=add')); ?>" class="btn btn-primary btn-sm"><i class="bi bi-upload me-1"></i>Upload</a>
</div>

<form method="get" class="row g-2 mb-3">
  <div class="col-auto">
    <label class="form-label small fw-bold mb-1">Year</label>
    <select name="year" class="form-select form-select-sm">
      <option value="">All years</option>
      <?php $yearsOpts = []; for($y=1990; $y<=2100; $y++) $yearsOpts[]=(string)$y; foreach(($years ?? []) as $ex){ $ex=(string)$ex; if($ex!=='' && !in_array($ex,$yearsOpts,true)) $yearsOpts[]=$ex; } sort($yearsOpts,SORT_NATURAL); foreach($yearsOpts as $yv): $yv=(string)$yv; ?>
        <option value="<?php echo h($yv); ?>"<?php echo ((string)$yearFilter===$yv)?' selected':''; ?>><?php echo h($yv); ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-auto">
    <label class="form-label small fw-bold mb-1">Form</label>
    <select name="form" class="form-select form-select-sm">
      <option value="">All forms</option>
      <?php foreach ($forms as $f) echo '<option value="' . h($f) . '"' . ($formFilter === $f ? ' selected' : '') . '>' . h($f) . '</option>'; ?>
    </select>
  </div>
  <div class="col-auto">
    <label class="form-label small fw-bold mb-1">Subject</label>
    <select name="subject" class="form-select form-select-sm">
      <option value="0">All subjects</option>
      <?php foreach ($subjects as $s) echo '<option value="' . (int)$s['id'] . '"' . ($subjectFilter === (int)$s['id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>'; ?>
    </select>
  </div>
  <div class="col-auto align-self-end">
    <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
    <?php if ($yearFilter !== '' || $formFilter !== '' || $subjectFilter > 0): ?><a href="<?php echo h(url('super/scheme_works.php')); ?>" class="btn btn-sm btn-outline-secondary">Clear</a><?php endif; ?>
  </div>
</form>

<?php if (!$docs): ?>
  <div class="alert alert-info">No documents yet. Click <b>Upload</b> to add one.</div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-striped table-hover sw-tbl">
  <thead class="table-light"><tr>
    <th>Year</th><th>Form</th><th>Subject</th><th>Title</th><th>File</th><th>Size</th><th class="text-end">Actions</th>
  </tr></thead>
  <tbody>
  <?php foreach ($docs as $d): ?>
    <tr>
      <td><?php echo h($d['year_label']); ?></td>
      <td><?php echo h($d['form_label']); ?></td>
      <td><?php echo h($d['subject_name']); ?></td>
      <td><?php echo h($d['title']); ?></td>
      <td class="text-muted">Hidden</td>
      <td><?php echo number_format($d['size']/1024,1); ?> KB</td>
      <td class="text-end">
        <a href="<?php echo h(url('super/scheme_works.php?action=edit&id=' . (int)$d['id'])); ?>" class="btn btn-sm btn-outline-secondary" title="Edit"><i class="bi bi-pencil"></i></a>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#viewModal"
                data-year="<?php echo h($d['year_label']); ?>" data-form="<?php echo h($d['form_label']); ?>"
                data-subject="<?php echo h($d['subject_name']); ?>" data-title="<?php echo h($d['title']); ?>"
                data-file="Hidden" data-size="<?php echo number_format($d['size']/1024,1); ?> KB"
                data-date="<?php echo h(date('d M Y', strtotime((string)$d['uploaded_at']))); ?>"
                data-download="<?php echo h(url('teaching/scheme_works.php?download=' . (int)$d['id'])); ?>"><i class="bi bi-eye"></i></button>
        <form method="post" class="d-inline" onsubmit="return confirm('Delete this document?');">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?php echo (int)$d['id']; ?>">
          <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<!-- View details modal -->
<div class="modal fade" id="viewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-eye me-1"></i> Scheme details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <dl class="row mb-0">
          <dt class="col-4">Year</dt><dd class="col-8" id="vmYear"></dd>
          <dt class="col-4">Form</dt><dd class="col-8" id="vmForm"></dd>
          <dt class="col-4">Subject</dt><dd class="col-8" id="vmSubject"></dd>
          <dt class="col-4">Title</dt><dd class="col-8" id="vmTitle"></dd>
          <dt class="col-4">File</dt><dd class="col-8" id="vmFile"></dd>
          <dt class="col-4">Size</dt><dd class="col-8" id="vmSize"></dd>
          <dt class="col-4">Uploaded</dt><dd class="col-8" id="vmDate"></dd>
        </dl>
      </div>
      <div class="modal-footer">
        <a id="vmDownload" href="#" class="btn btn-primary"><i class="bi bi-download me-1"></i>Download</a>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>
<script>
(function(){
  var m = document.getElementById('viewModal');
  if(!m) return;
  m.addEventListener('show.bs.modal', function(e){
    var b = e.relatedTarget;
    document.getElementById('vmYear').textContent = b.getAttribute('data-year') || '';
    document.getElementById('vmForm').textContent = b.getAttribute('data-form') || '';
    document.getElementById('vmSubject').textContent = b.getAttribute('data-subject') || '';
    document.getElementById('vmTitle').textContent = b.getAttribute('data-title') || '';
    document.getElementById('vmFile').textContent = b.getAttribute('data-file') || '';
    document.getElementById('vmSize').textContent = b.getAttribute('data-size') || '';
    document.getElementById('vmDate').textContent = b.getAttribute('data-date') || '';
    document.getElementById('vmDownload').setAttribute('href', b.getAttribute('data-download') || '#');
  });
})();
</script>
<?php layout_end(); ?>
