<?php
require_once __DIR__ . '/../lib/timetable.php';
require_once __DIR__ . '/../lib/timetable_auto.php'; // tta_plan_streams() kwa mgawanyo wa stream kutoka idadi ya wanafunzi
require_once __DIR__ . '/../lib/layout.php';
require_school_admin();

/** Signature ya maadili ya fomu: preview inatumika tu kama maadili hayajabadilika. */
function tt_preview_signature(array $data) {
    return md5(json_encode([
        'group' => $data['group'] ?? '',
        'sessions' => $data['sessions_per_day'] ?? 0,
        'duration' => $data['session_duration'] ?? 0,
        'start' => $data['start_time'] ?? '',
        'end' => $data['end_time'] ?? '',
        'days' => $data['days'] ?? [],
        'breaks' => tt_plain_breaks($data['breaks'] ?? []),
        'events' => tt_plain_events($data['events'] ?? []),
        'requirements' => $data['requirements'] ?? [],
    ]));
}

$school_id = active_school_id();
$me = user();
$ready = tt_tables_ready();
$years = teaching_years();
$year = teaching_year((int)($_POST['year_id'] ?? $_GET['year_id'] ?? 0));

$group = (string)($_POST['group'] ?? $_GET['group'] ?? 'ordinary');
if (!in_array($group, ['ordinary', 'advance', 'all'], true)) $group = 'ordinary';

$isPost = is_post();

/* ---------------- Hatua (steps) na draft ---------------- */

$draftKey   = 'tt_new_draft_' . (int)$school_id . '_' . (int)$year['id'] . '_' . $group;
$previewKey = $draftKey . '_preview';
$maxStep    = max(1, min(8, (int)($_SESSION[$draftKey]['max_step'] ?? 1)));

// "Start over": clear the saved draft and preview for this year + group.
if (isset($_GET['reset'])) {
    unset($_SESSION[$draftKey], $_SESSION[$previewKey]);
    redirect('teaching/timetable_new.php?year_id=' . (int)$year['id'] . '&group=' . urlencode($group));
}

// On a normal page load, restore the last saved step (Save & Next / Preview / Apply).
if (!$isPost && !empty($_SESSION[$draftKey]['post']) && is_array($_SESSION[$draftKey]['post'])) {
    $_POST = $_SESSION[$draftKey]['post'];
    $isPost = true;
}

$step = (int)($_GET['step'] ?? ($_SESSION[$draftKey]['step'] ?? 1));
$step = max(1, min($maxStep, $step));

$classes = tt_classes_for_group($group);
$classMap = [];
foreach ($classes as $c) $classMap[(int)$c['id']] = $c;

/* ---------------- Mikondo (streams) ---------------- */

// Idadi ya mikondo kwa kila darasa; 0 = kutoka streams za wanafunzi.
$countBag = is_array($_POST['streams_class'] ?? null) ? $_POST['streams_class']
          : (is_array($_GET['streams_class'] ?? null) ? $_GET['streams_class'] : []);
$classStreamCount = [];
foreach ($countBag as $cid => $n) {
    $classStreamCount[(int)$cid] = max(0, min(TTA_MAX_STREAMS, (int)$n));
}

// Majina ya mikondo hupangwa kiotomatiki: A, B, C...
$providedLabels = [];

// Mpango wa kila darasa: automatic (0) au idadi iliyowekwa kwa mkono.
$classPlans = [];
if ($classMap) {
    try {
        foreach (array_keys($classMap) as $cid) {
            $classPlans[(int)$cid] = tta_plan_streams($school_id, (int)$cid, (int)($classStreamCount[(int)$cid] ?? 0));
        }
    } catch (Exception $e) {
        // Bila safu ya `stream` kwenye students, tunaendelea bila kugawanya.
        $classPlans = [];
    }
}

// Majina ya mikondo kwa kila darasa (A, B, C... au yaliyowekwa kwa mkono).
$streamMap = tta_stream_map($classPlans, $providedLabels);
$labelPool = $streamMap['labels'];
$classStreams = $streamMap['classes'];
foreach ($classMap as $cid => $c) {
    if (!isset($classStreams[(int)$cid])) $classStreams[(int)$cid] = [''];
}

$defaultBreaks = [
    ['name' => 'Tea Break', 'start' => '10:40', 'end' => '11:10'],
    ['name' => 'Lunch Break', 'start' => '14:30', 'end' => '15:10'],
];
$defaultEvents = [
    ['name' => 'Religion', 'day' => 'FRI', 'start' => '13:20', 'end' => '14:00'],
];

$errors = [];
$savedId = 0;

/* ---------------- Form values ---------------- */

$fSessions = $isPost ? (int)($_POST['sessions_per_day'] ?? 11) : 11;
$fSessions = max(1, min(14, $fSessions));
$fDuration = $isPost ? (int)($_POST['session_duration'] ?? 40) : 40;
$fDuration = max(15, min(120, $fDuration));
$fStart = $isPost ? trim((string)($_POST['start_time'] ?? '08:00')) : '08:00';
if (teaching_time_minutes($fStart) === null) $fStart = '08:00';
$fEnd = $isPost ? trim((string)($_POST['end_time'] ?? '16:30')) : '16:30';
if (teaching_time_minutes($fEnd) === null) $fEnd = '16:30';
$fSat = $isPost ? !empty($_POST['include_saturday']) : false;
$fSun = $isPost ? !empty($_POST['include_sunday']) : false;

$rawBreaks = $isPost ? (is_array($_POST['breaks'] ?? null) ? $_POST['breaks'] : []) : $defaultBreaks;
$rawEvents = $isPost ? (is_array($_POST['events'] ?? null) ? $_POST['events'] : []) : $defaultEvents;
if (!$rawBreaks) $rawBreaks = [['name' => '', 'start' => '', 'end' => '']];
if (!$rawEvents) $rawEvents = [['name' => '', 'day' => '', 'start' => '', 'end' => '']];

$days = tt_days($fSat, $fSun);
$cfgBreaks = tt_normalize_breaks($rawBreaks);
$cfgEvents = tt_normalize_events($rawEvents, $days);
$slots = teaching_timetable_timeslots($fSessions, $fDuration, $fStart, $cfgBreaks);
// Vipindi vyote vya wiki: siku 5 × vipindi 12 = 60 nafasi (bila matukio).
$capacity = tt_capacity(['days' => $days, 'slots' => $slots, 'breaks' => $cfgBreaks, 'events' => $cfgEvents]);
$remedialSlots = count(tt_remedial_nos(['days' => $days, 'slots' => $slots, 'breaks' => $cfgBreaks]));

/* Requirements: values submitted by POST, otherwise defaults (kwa kila stream). */
// Defaults za mtaala kwa kila stream: hizi hujazwa kwanza ili kubadilisha
// idadi ya mikondo (Apply) kusiondoe vipindi vilivyokwishajazwa.
$reqValues = [];
$defaults = tt_default_requirements($classes, $capacity);
foreach ($defaults as $r) {
    $rcid = (int)$r['class_id'];
    foreach (array_keys($classStreams[$rcid] ?? ['']) as $si) {
        $reqValues[$rcid][(int)$r['subject_id']][$si] = (int)$r['periods_per_week'];
    }
}
// Kisha maadili yaliyowasilishwa (pamoja na 0) yanachukua nafasi ya defaults.
if ($isPost) {
    foreach (($_POST['required'] ?? []) as $cid => $subs) {
        if (!is_array($subs) || !isset($classMap[(int)$cid])) continue;
        foreach ($subs as $sid => $byStream) {
            $streamIdx = array_keys($classStreams[(int)$cid] ?? ['']);
            if (!is_array($byStream)) {
                // Namba moja hutumika kwa mikondo yote ya darasa hilo.
                foreach ($streamIdx as $si) {
                    $reqValues[(int)$cid][(int)$sid][(int)$si] = max(0, (int)$byStream);
                }
                continue;
            }
            foreach ($byStream as $si => $n) {
                $si = (int)$si;
                if (!isset($classStreams[(int)$cid][$si])) continue;
                $reqValues[(int)$cid][(int)$sid][$si] = max(0, (int)$n);
            }
        }
    }
}

/* ---------------- Uzalishaji / hatua ---------------- */

if (is_post()) csrf_check();

/* Publish kutoka tab ya Timetable (baada ya kuunda ratiba). */
if (is_post() && ($_POST['action'] ?? '') === 'publish') {
    $pid = (int)($_POST['id'] ?? 0);
    if ($pid && tt_publish($pid, $school_id)) {
        flash('success', 'Timetable published successfully.');
    } else {
        flash('danger', 'Could not publish the timetable.');
    }
    $back = trim((string)($_POST['back'] ?? ''));
    if ($back === 'new') redirect('teaching/timetable_new.php?year_id=' . (int)$year['id'] . '&group=' . urlencode($group) . '&created=' . $pid);
    redirect('teaching/timetable.php?id=' . $pid);
}

/* Regenerate kutoka tab ya Timetable (baada ya kuunda/kuona ratiba). */
if (is_post() && ($_POST['action'] ?? '') === 'regenerate') {
    $rid = (int)($_POST['id'] ?? 0);
    $ttReg = $rid ? tt_load($rid, $school_id) : null;
    $res = $rid ? tt_regenerate($rid, $school_id) : ['ok' => false, 'message' => 'Timetable not found.'];
    flash(!empty($res['ok']) ? 'success' : 'danger', (string)($res['message'] ?? 'Could not regenerate timetable.'));
    $y = (int)($ttReg['academic_year_id'] ?? $year['id']);
    $g = (string)($ttReg['group_level'] ?? $group);
    redirect('teaching/timetable_new.php?year_id=' . $y . '&group=' . urlencode($g) . '&created=' . $rid);
}

$action = is_post() ? (string)($_POST['action'] ?? '') : '';

// "Save & Next", tabs na "Apply streams": hifadhi fomu kwenye session kisha
// nenda kwenye hatua husika. Hakuna ratiba inayozalishwa hapa.
if (is_post() && in_array($action, ['step', 'apply'], true)) {
    // "Apply streams" hunyoosha upya fomu na kurudi kwenye hatua ya Streams (3).
    $target = $action === 'apply' ? 3 : (int)($_POST['step'] ?? ($step + 1));
    $target = max(1, min(8, $target));
    // Usiruhusu kuruka mbele zaidi ya hatua moja (ulinzi wa upande wa server).
    if ($target > $maxStep + 1) $target = min(8, $maxStep + 1);
    $_SESSION[$draftKey] = [
        'post' => $_POST,
        'step' => $target,
        'max_step' => max($maxStep, $target),
        'time' => time(),
    ];
    unset($_SESSION[$previewKey]);
    redirect('teaching/timetable_new.php?year_id=' . (int)$year['id']
        . '&group=' . urlencode($group) . '&step=' . $target);
}

// "Preview" na "Create": hakiki maadili, kisha zalisha ratiba.
if (is_post() && in_array($action, ['preview', 'create', ''], true)) {
    // Preview mpya: ondoa ya zamani kabla ya kuhakiki.
    if ($action === 'preview') unset($_SESSION[$previewKey]);

    // Mikondo ya kila darasa inaingizwa kwa mpangilio wa $labelPool (A, B, C...).
    $input = $_POST;
    $input['streams'] = $labelPool;
    // Tumia maadili yaliyoonyeshwa kwenye fomu (defaults za kila stream
    // zimekwisha kujazwa), si maadili ghafi ya POST pekee.
    $input['required'] = $reqValues;
    $input['class_streams'] = $classStreams;
    $check = tt_validate_input($input, $school_id);
    $data = $check['data'];
    $errors = $check['errors'];

    if (!$errors) {
        $genAssign = teaching_assignments_map($school_id);
        $weekSlots = (int)($data['capacity'] ?? 0);

        // Mgongano wa kudumu: mwalimu anahitajika vipindi vingi kuliko nafasi za wiki.
        foreach (tt_teacher_load($data['requirements'], $genAssign, $weekSlots) as $t) {
            $errors[] = 'Teacher ' . $t['name'] . ' is required for ' . $t['periods']
                . ' periods a week but only ' . $weekSlots . ' slots exist. Reduce that teacher\'s periods, add sessions per day, or include Saturday.';
        }
    }

    if (!$errors) {
        $sig = tt_preview_signature($data);

        if ($action === 'preview') {
            $result = tt_generate($data, $genAssign, $school_id);
            if (empty($result['ok'])) {
                $errors = array_merge($errors, (array)($result['errors'] ?? ['Could not generate the preview.']));
            } else {
                $_SESSION[$previewKey] = [
                    'sig' => $sig,
                    'data' => $data,
                    'entries' => $result['entries'],
                    'time' => time(),
                ];
                $_SESSION[$draftKey] = [
                    'post' => $_POST,
                    'step' => 8,
                    'max_step' => 8,
                    'time' => time(),
                ];
                redirect('teaching/timetable_new.php?year_id=' . (int)$year['id']
                    . '&group=' . urlencode($group) . '&step=8');
            }
        } else {
            // Create: tumia preview iliyoonyeshwa kama maadili hayajabadilika.
            $savedPreview = $_SESSION[$previewKey] ?? null;
            $usePreview = is_array($savedPreview) && !empty($savedPreview['entries'])
                && hash_equals((string)($savedPreview['sig'] ?? ''), $sig);

            if (!$usePreview) {
                // Hakuna preview inayolingana: zalisha preview kwanza, usihifadhi.
                unset($_SESSION[$previewKey]);
                $result = tt_generate($data, $genAssign, $school_id);
                if (empty($result['ok'])) {
                    $errors = array_merge($errors, (array)($result['errors'] ?? ['Could not generate the preview.']));
                } else {
                    $_SESSION[$previewKey] = [
                        'sig' => $sig,
                        'data' => $data,
                        'entries' => $result['entries'],
                        'time' => time(),
                    ];
                    $_SESSION[$draftKey] = [
                        'post' => $_POST,
                        'step' => 8,
                        'max_step' => 8,
                        'time' => time(),
                    ];
                    flash('info', 'Please review the timetable preview below, then click <b>Create Timetable</b> to save it.');
                    redirect('teaching/timetable_new.php?year_id=' . (int)$year['id']
                        . '&group=' . urlencode($group) . '&step=8');
                }
            } else {
                try {
                    $savedId = tt_save($school_id, (int)$year['id'], $data, $data['requirements'], $savedPreview['entries'], (int)($me['id'] ?? 0));
                    unset($_SESSION[$draftKey], $_SESSION[$previewKey]);
                    $clash = tt_clash_report($savedPreview['entries']);
                    flash('success', 'The timetable was generated successfully (' . count($savedPreview['entries']) . ' periods, '
                        . (int)$clash['teacher'] . ' teacher clashes, ' . (int)$clash['stream'] . ' class clashes).'
                        . ' Click <b>Publish</b> so that teachers and students see it as the official timetable.');
                    redirect('teaching/timetable_new.php?year_id=' . (int)$year['id']
                        . '&group=' . urlencode($group) . '&created=' . (int)$savedId);
                } catch (Exception $e) {
                    $errors[] = 'Could not save the timetable: ' . $e->getMessage();
                }
            }
        }
    }

    // Kama kuna hitilafu, baki kwenye hatua ya Preview ili mtumiaji arekebishe.
    $step = 8;
    $maxStep = 8;
    $_SESSION[$draftKey] = [
        'post' => $_POST,
        'step' => 8,
        'max_step' => 8,
        'time' => time(),
    ];
}

/* Preview iliyohifadhiwa (baada ya Preview / Create kushindwa). */
$preview = $_SESSION[$previewKey] ?? null;
$previewMatrix = null;
$previewClash = ['teacher' => 0, 'stream' => 0];
if ($preview && !empty($preview['entries'])) {
    $pdata = (array)($preview['data'] ?? []);
    $previewTt = [
        'sessions_per_day' => (int)($pdata['sessions_per_day'] ?? $fSessions),
        'session_duration' => (int)($pdata['session_duration'] ?? $fDuration),
        'start_time' => (string)($pdata['start_time'] ?? $fStart),
        'end_time' => (string)($pdata['end_time'] ?? $fEnd),
        'include_saturday' => !empty($pdata['include_saturday']) ? 1 : 0,
        'include_sunday' => !empty($pdata['include_sunday']) ? 1 : 0,
        'breaks_json' => json_encode(tt_plain_breaks($pdata['breaks'] ?? []), JSON_UNESCAPED_UNICODE),
        'events_json' => json_encode(tt_plain_events($pdata['events'] ?? []), JSON_UNESCAPED_UNICODE),
        'entries' => $preview['entries'],
        'requirements' => $pdata['requirements'] ?? [],
    ];
    $previewMatrix = tt_build_matrix($previewTt, array_values($classMap));
    $previewClash = tt_clash_report($preview['entries']);
}

/* Subjects for each class */
$classSubjects = [];
if ($classMap) {
    $ids = array_keys($classMap);
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (q_all("SELECT cs.class_id, s.id, s.name, s.abbr FROM class_subjects cs
                    JOIN subjects s ON s.id = cs.subject_id
                    WHERE cs.class_id IN ($in) ORDER BY s.name", $ids) as $r) {
        $classSubjects[(int)$r['class_id']][] = $r;
    }
}
$assignMap = teaching_assignments_map($school_id);

$totalAssignments = (int)q_val('SELECT COUNT(*) FROM teacher_assignments ta JOIN users u ON u.id = ta.teacher_id
                               WHERE u.school_id = ? AND u.active = 1', [$school_id]);
$missingTeachers = 0;
foreach ($classMap as $cid => $c) {
    foreach ($classSubjects[$cid] ?? [] as $s) {
        foreach ($classStreams[(int)$cid] ?? [''] as $si => $stream) {
            if ((int)($reqValues[$cid][(int)$s['id']][$si] ?? 0) > 0
                && !tt_assignment_for($assignMap, $cid, (int)$s['id'], (string)$stream)) $missingTeachers++;
        }
    }
}

/* ---------------- Ratiba iliyoundwa (tab ya Timetable) ---------------- */

$createdId = (int)($_GET['created'] ?? 0);
$createdTt = ($createdId && $ready) ? tt_load($createdId, $school_id) : null;
$createdMatrix = null;
$createdClash = ['teacher' => 0, 'stream' => 0];
$createdClassId = (int)($_GET['class_id'] ?? 0);
$createdTeacherId = (int)($_GET['teacher_id'] ?? 0);
if ($createdClassId > 0 && $createdTeacherId > 0) { $createdClassId = 0; }
$createdClasses = $createdTt ? tt_classes_for_group((string)$createdTt['group_level']) : [];
if ($createdClassId) {
    $createdClasses = array_values(array_filter($createdClasses, function ($c) use ($createdClassId) {
        return (int)$c['id'] === $createdClassId;
    }));
}
if ($createdTt) {
    $createdMatrix = tt_build_matrix($createdTt, $createdClasses, ['teacher_id' => $createdTeacherId]);
    $createdClash = tt_clash_report((array)$createdTt['entries']);
}

/* Distinct teachers for this timetable (for per-teacher view). */
$createdTeacherOptions = [];
if ($createdTt) {
    $createdTeacherOptions = q_all('SELECT DISTINCT u.id, u.full_name FROM timetable_entries e JOIN users u ON u.id = e.teacher_id WHERE e.timetable_id = ? ORDER BY u.full_name', [(int)$createdTt['id']]);
}
$createdClassOptions = $createdTt ? tt_classes_for_group((string)$createdTt['group_level']) : [];

/* Export ya ratiba iliyoundwa (Excel / PDF). */
if ($createdTt && ($_GET['action'] ?? '') === 'export' && !empty($createdMatrix['rows'])) {
    $fmt = (string)($_GET['format'] ?? 'xlsx');    $sc = active_school();
    $ttcSchool = tt_school_title($sc['name'] ?? system_name());
    $schoolNameRaw = trim((string)($sc['name'] ?? system_name()));
    $createdDate = !empty($createdTt['created_at']) ? strtotime($createdTt['created_at']) : time();
    $monthYear = date('M Y', $createdDate);
    if ($createdTeacherId > 0) {
        $teacherName = '';
        foreach ($createdTeacherOptions as $to) {
            if ((int)$to['id'] === $createdTeacherId) { $teacherName = (string)$to['full_name']; break; }
        }
        $ttcFile = $teacherName . ', ' . $schoolNameRaw . ' ' . $monthYear;
        $ttcTitle = 'TEACHER TIMETABLE';
    } elseif ($createdClassId > 0) {
        $className = '';
        foreach ($createdClassOptions as $co) {
            if ((int)$co['id'] === $createdClassId) { $className = (string)$co['name']; break; }
        }
        $ttcFile = $schoolNameRaw . ' ' . $className . ' Class Timetable';
        $ttcTitle = 'CLASS TIMETABLE: ' . strtoupper(trim($className));
    } else {
        $ttcFile = 'General Timetable for ' . $schoolNameRaw . ', ' . $monthYear;
        $ttcTitle = 'GENERAL TEACHING TIMETABLE';
    }
    if ($fmt === 'pdf_a4') tt_send_pdf($ttcFile, $ttcTitle, '', $createdMatrix, 'A4', $ttcSchool);
    elseif ($fmt === 'pdf_a3') tt_send_pdf($ttcFile, $ttcTitle, '', $createdMatrix, 'A3', $ttcSchool);
    else tt_send_xlsx($ttcFile, $ttcTitle, '', $createdMatrix, 'A3', $ttcSchool);
}

layout_start('Create New Timetable', 'teach');
teaching_nav('timetable');
?>

<style>
.tt-steps .nav-link {
  display: inline-flex; align-items: center; gap: .45rem;
  color: #495057; background: #fff; border: 1px solid #dee2e6;
  border-radius: .5rem; padding: .45rem .8rem; font-weight: 600; font-size: .875rem;
}
.tt-steps .nav-link:hover:not(:disabled) { border-color: #0d6efd; color: #0d6efd; }
.tt-steps .nav-link.active { background: #0d6efd; border-color: #0d6efd; color: #fff; }
.tt-steps .nav-link.active:hover:not(:disabled) { color: #000; border-color: #0d6efd; }
.tt-steps .nav-link:disabled { opacity: .5; cursor: not-allowed; }
.tt-steps .tt-step-num {
  display: inline-flex; align-items: center; justify-content: center;
  width: 1.4rem; height: 1.4rem; border-radius: 50%;
  background: rgba(13, 110, 253, .12); color: #0d6efd; font-size: .75rem; font-weight: 700;
}
.tt-steps .nav-link.active .tt-step-num { background: rgba(255, 255, 255, .25); color: #fff; }
.tt-steps .nav-link:disabled .tt-step-num { background: #e9ecef; color: #adb5bd; }
.tt-step-panes > .tt-step-pane { display: none; }
.tt-step-panes > .tt-step-pane.active { display: block; }
</style>

<?php $ttStepLabels = [1 => 'Info', 2 => 'Level', 3 => 'Streams', 4 => 'Basic settings', 5 => 'Breaks', 6 => 'Events', 7 => 'Required periods', 8 => 'Preview']; ?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 pb-2" style="border-bottom:1px solid #dee2e6;">
  <ul class="nav nav-pills tt-steps flex-wrap gap-2 mb-0" id="ttStepTabs">
    <li class="nav-item">
      <a class="nav-link" href="<?php echo h(url('teaching/timetable.php')); ?>"><i class="bi bi-arrow-left"></i> Back</a>
    </li>
    <?php foreach ($ttStepLabels as $n => $label): ?>
      <li class="nav-item">
        <button type="submit" form="ttForm" name="action" value="step" class="nav-link<?php echo $n === $step ? ' active' : ''; ?>" data-step="<?php echo (int)$n; ?>"<?php echo $n > $maxStep ? ' disabled' : ''; ?> onclick="return ttGoTab(<?php echo (int)$n; ?>)">
          <span class="tt-step-num"><?php echo (int)$n; ?></span> <?php echo h($label); ?>
        </button>
      </li>
    <?php endforeach; ?>
    <?php if ($createdTt): ?>
      <li class="nav-item">
        <a class="nav-link active" href="<?php echo h(url('teaching/timetable_new.php?year_id=' . (int)$year['id'] . '&group=' . urlencode($group) . '&created=' . (int)$createdTt['id'])); ?>">
          <i class="bi bi-calendar3-week"></i> Published
        </a>
      </li>
    <?php endif; ?>
  </ul>
</div>

<?php if ($createdTt): ?>
<style><?php echo tt_css(); ?></style>
<div class="card shadow-sm mb-3">
  <div class="card-body d-flex flex-wrap align-items-center gap-3 small">
    <span><b>Status:</b>
      <span class="badge text-bg-<?php echo $createdTt['status'] === 'Active' ? 'success' : ($createdTt['status'] === 'Pending' ? 'warning text-dark' : 'secondary'); ?>">
        <?php echo h($createdTt['status'] === 'Active' ? 'Published' : ($createdTt['status'] === 'Pending' ? 'Unpublished' : $createdTt['status'])); ?>
      </span>
    </span>
    <span><b>Periods placed:</b> <?php echo (int)count((array)$createdTt['entries']); ?></span>
    <span><b>Teacher clashes:</b> <?php echo (int)$createdClash['teacher']; ?></span>
    <span><b>Class/stream clashes:</b> <?php echo (int)$createdClash['stream']; ?></span>
    <form method="get" class="d-flex flex-wrap gap-2 align-items-center m-0" id="ttCreatedFilter">
      <input type="hidden" name="year_id" value="<?php echo (int)$year['id']; ?>">
      <input type="hidden" name="group" value="<?php echo h($group); ?>">
      <input type="hidden" name="created" value="<?php echo (int)$createdTt['id']; ?>">
      <select name="class_id" class="form-select form-select-sm" style="width:auto;min-width:150px" onchange="this.form.submit()">
        <option value="0">All classes</option>
        <?php foreach ($createdClassOptions as $c): ?>
          <option value="<?php echo (int)$c['id']; ?>"<?php echo $createdClassId === (int)$c['id'] ? ' selected' : ''; ?>><?php echo h($c['name']); ?></option>
        <?php endforeach; ?>
      </select>
      <select name="teacher_id" class="form-select form-select-sm" style="width:auto;min-width:180px" onchange="this.form.submit()">
        <option value="0">All teachers</option>
        <?php foreach ($createdTeacherOptions as $t): ?>
          <option value="<?php echo (int)$t['id']; ?>"<?php echo $createdTeacherId === (int)$t['id'] ? ' selected' : ''; ?>><?php echo h($t['full_name']); ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <span class="d-flex flex-wrap gap-2 ms-auto">
      <?php if ($createdTt): ?>
        <form method="post" class="m-0">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="action" value="regenerate">
          <input type="hidden" name="id" value="<?php echo (int)$createdTt['id']; ?>">
          <input type="hidden" name="back" value="new">
          <button type="submit" class="btn btn-sm btn-outline-primary fw-bold" title="Regenerate" aria-label="Regenerate"><i class="bi bi-arrow-repeat"></i></button>
        </form>
        <form method="post" class="m-0" id="ttPublishForm" onsubmit="return ttConfirmPublish(event)">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="action" value="publish">
          <input type="hidden" name="id" value="<?php echo (int)$createdTt['id']; ?>">
          <input type="hidden" name="back" value="new">
          <button type="button" class="btn btn-sm btn-warning fw-bold" data-bs-toggle="modal" data-bs-target="#ttPublishModal" title="<?php echo (($createdTt['status'] ?? '') === 'Active') ? 'Republish' : 'Publish'; ?>" aria-label="<?php echo (($createdTt['status'] ?? '') === 'Active') ? 'Republish' : 'Publish'; ?>">
            <i class="bi bi-calendar-check"></i>
          </button>
        </form>
      <?php endif; ?>
      <?php if (!empty($createdMatrix['rows'])): ?>
        <div class="dropdown">
          <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-download"></i> Export
          </button>
          <ul class="dropdown-menu">
            <?php $ttcBase = ['year_id' => (int)$year['id'], 'group' => $group, 'created' => (int)$createdTt['id'], 'action' => 'export', 'class_id' => $createdClassId, 'teacher_id' => $createdTeacherId]; ?>
            <li><a class="dropdown-item" href="<?php echo h(url('teaching/timetable_new.php?' . http_build_query(array_merge($ttcBase, ['format' => 'xlsx'])))); ?>"><i class="bi bi-file-earmark-excel"></i> Excel (.xlsx)</a></li>
            <li><a class="dropdown-item" href="<?php echo h(url('teaching/timetable_new.php?' . http_build_query(array_merge($ttcBase, ['format' => 'pdf_a4'])))); ?>"><i class="bi bi-file-earmark-pdf"></i> PDF (A4)</a></li>
            <li><a class="dropdown-item" href="<?php echo h(url('teaching/timetable_new.php?' . http_build_query(array_merge($ttcBase, ['format' => 'pdf_a3'])))); ?>"><i class="bi bi-file-earmark-pdf"></i> PDF (A3)</a></li>
          </ul>
        </div>
      <?php endif; ?>
    </span>
  </div>
</div>

<script>
(function(){
  var cf = document.getElementById('ttCreatedFilter');
  if (!cf) return;
  var cs = cf.querySelector('select[name="class_id"]');
  var ts = cf.querySelector('select[name="teacher_id"]');
  if (!cs || !ts) return;
  cs.addEventListener('change', function(){ if (cs.value !== '0') ts.value = '0'; });
  ts.addEventListener('change', function(){ if (ts.value !== '0') cs.value = '0'; });
})();
</script>
<?php echo tt_render_table($createdMatrix); ?>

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
<script>
  var ttPendingPublishForm = null;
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
    var f = document.getElementById('ttPublishForm');
    if (f) f.submit();
  }
</script>
<?php layout_end(); return; ?>
<?php endif; ?>

<?php if (!$ready): ?>
  <div class="alert alert-danger">
    The timetable tables are not installed. The administrator should import <code>database/migration_teaching.sql</code> first.
  </div>
<?php endif; ?>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle"></i> There are errors:</div>
    <ul class="mb-0 small">
      <?php foreach ($errors as $err): ?><li><?php echo h($err); ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<form method="post" id="ttForm" novalidate>
  <?php echo csrf_field(); ?>
  <input type="hidden" name="step" id="ttStepInput" value="<?php echo (int)$step; ?>">

  <div class="tt-step-panes" id="ttStepPanes">

  <div class="tt-step-pane<?php echo $step === 1 ? ' active' : ''; ?>" data-step="1">
  <div class="card shadow-sm mb-3"><div class="card-body">
    <p class="mb-1">Fill in all the information in the following steps to create a new timetable.</p>
    <div class="fw-bold">Information &amp; tips <i class="bi bi-lightbulb-fill text-warning"></i></div>
    <ul class="mb-0 small">
      <li>Make sure every subject has an assigned teacher.</li>
      <li>Make sure the session and break times do not overlap.</li>
      <li>You can change the number of periods per week for each class and subject.</li>
      <li>If you enter streams, each stream gets its own row (for example: Form I A, Form I B); leave the stream names empty to split the class from enrolment.</li>
      <li>Periods are placed without clashes: one teacher is never in two classes at the same time, and no stream gets two subjects in the same period.</li>
      <li>If generation fails, add more sessions per day or include Saturday.</li>
    </ul>
  </div></div>
  <?php if ($missingTeachers > 0): ?>
    <div class="alert alert-warning mb-0">
      <b>Teacher assignment:</b> there are <b><?php echo (int)$missingTeachers; ?></b> subject(s) with required periods but no assigned teacher.
      The timetable will still be generated, but the teacher's name will not appear. Assign teachers under
      <a href="<?php echo h(url('admin/assignments.php')); ?>">Assignments</a> for the best result.
    </div>
  <?php endif; ?>
  </div><!-- /step 1 -->

  <div class="tt-step-pane<?php echo $step === 2 ? ' active' : ''; ?>" data-step="2">
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-2 align-items-end">
        <div class="col-12 col-md-5">
          <label class="form-label small fw-bold mb-1">Academic year</label>
          <select name="year_id" class="form-select form-select-sm" required>
            <?php foreach ($years as $y): ?>
              <option value="<?php echo (int)$y['id']; ?>"<?php echo (int)$year['id'] === (int)$y['id'] ? ' selected' : ''; ?>><?php echo h($y['name']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-md-5">
          <label class="form-label small fw-bold mb-1">Group</label>
          <select name="group" class="form-select form-select-sm" required>
            <?php foreach (tt_groups() as $g => $label): ?>
              <option value="<?php echo h($g); ?>"<?php echo $group === $g ? ' selected' : ''; ?>><?php echo h($label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="small text-muted mt-3">
        The selected group has <b><?php echo count($classMap); ?></b> class(es). Period slots per week for each stream:
        <b><?php echo (int)$capacity; ?></b> (days <?php echo count($days); ?> &times; sessions <?php echo (int)$fSessions; ?>, excluding event times).
        <?php if ($remedialSlots > 0): ?>
          Any session left free after the required periods are placed is filled with a <b>remedial</b> science/art mix.
        <?php endif; ?>
      </div>
    </div>
  </div>
  </div><!-- /step 2 -->

  <div class="tt-step-pane<?php echo $step === 3 ? ' active' : ''; ?>" data-step="3">
  <?php if (!$classMap): ?>
    <div class="alert alert-info">There are no classes in this group. Choose another group in the <b>Level</b> step or add classes first.</div>
  <?php endif; ?>
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-3">
        <?php foreach ($classMap as $cid => $c): $cid = (int)$cid; $lbl = $classStreams[$cid] ?? ['']; ?>
          <div class="col-6 col-md-3">
            <div class="border rounded-3 p-2 h-100" style="background:#fff3cd;">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="fw-bold"><?php echo h($c['name']); ?></div>
                <span class="badge text-bg-primary"><?php echo ($lbl === ['']) ? '1' : count($lbl); ?> stream<?php echo ($lbl === [''] || count($lbl) === 1) ? '' : 's'; ?></span>
              </div>
              <label class="form-label small fw-bold mb-1">Number of streams</label>
              <input type="number" name="streams_class[<?php echo $cid; ?>]" class="form-control form-control-sm" style="background:#efefef;" min="0" max="<?php echo TTA_MAX_STREAMS; ?>" value="<?php echo (int)($classStreamCount[$cid] ?? 0); ?>">
              <div class="form-text">0 = whole class (no split)</div>
              <div class="small mt-2">
                <span class="text-muted">In use:</span>
                <?php if ($lbl === ['']): ?>
                  <span class="badge text-bg-secondary">Whole class</span>
                <?php else: ?>
                  <?php foreach ($lbl as $streamLabel): ?>
                    <span class="badge text-bg-light border"><?php echo h($streamLabel); ?></span>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
        <div class="form-text mb-0">
          Set the number of streams for each class yourself &mdash; every class may differ.
          Click <b>Apply streams</b> to show a period box for each stream below, then fill the periods per stream.
        </div>
        <button type="submit" name="action" value="apply" class="btn btn-sm btn-outline-primary flex-shrink-0">
          <i class="bi bi-arrow-repeat"></i> Apply streams
        </button>
      </div>
    </div>
  </div>

  </div><!-- /step 3 -->

  <div class="tt-step-pane<?php echo $step === 4 ? ' active' : ''; ?>" data-step="4">
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-6 col-lg-3">
          <label class="form-label small fw-bold mb-1">Sessions per day</label>
          <input type="number" name="sessions_per_day" class="form-control form-control-sm" min="1" max="14" required value="<?php echo (int)$fSessions; ?>">
        </div>
        <div class="col-6 col-lg-3">
          <label class="form-label small fw-bold mb-1">Session duration (minutes)</label>
          <input type="number" name="session_duration" class="form-control form-control-sm" min="15" max="120" required value="<?php echo (int)$fDuration; ?>">
        </div>
        <div class="col-6 col-lg-3">
          <label class="form-label small fw-bold mb-1">Start time</label>
          <input type="time" name="start_time" class="form-control form-control-sm" required value="<?php echo h($fStart); ?>">
        </div>
        <div class="col-6 col-lg-3">
          <label class="form-label small fw-bold mb-1">End time</label>
          <input type="time" name="end_time" class="form-control form-control-sm" required value="<?php echo h($fEnd); ?>">
        </div>
        <div class="col-6 col-lg-3">
          <div class="form-check mt-3">
            <input class="form-check-input" type="checkbox" name="include_saturday" id="includeSaturday" value="1"<?php echo $fSat ? ' checked' : ''; ?>>
            <label class="form-check-label small fw-bold" for="includeSaturday">Include Saturday</label>
          </div>
        </div>
        <div class="col-6 col-lg-3">
          <div class="form-check mt-3">
            <input class="form-check-input" type="checkbox" name="include_sunday" id="includeSunday" value="1"<?php echo $fSun ? ' checked' : ''; ?>>
            <label class="form-check-label small fw-bold" for="includeSunday">Include Sunday</label>
          </div>
        </div>
      </div>
      <div class="alert alert-light border mt-3 mb-0 small">
        Session times: <b><?php echo h($slots['start_text']); ?> - <?php echo h($slots['end_text']); ?></b>.
        Each stream has <b><?php echo (int)$capacity; ?></b> period slots per week (excluding event times).
      </div>
    </div>
  </div>

  </div><!-- /step 4 -->

  <div class="tt-step-pane<?php echo $step === 5 ? ' active' : ''; ?>" data-step="5">
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div id="breakRows">
        <?php foreach (array_values($rawBreaks) as $bi => $b): ?>
          <div class="row g-2 align-items-end mb-2 tt-break-row">
            <div class="col-12 col-md-4">
              <label class="form-label small fw-bold mb-1">Name</label>
              <input type="text" name="breaks[<?php echo $bi; ?>][name]" class="form-control form-control-sm" placeholder="Example: Breakfast" value="<?php echo h($b['name'] ?? ''); ?>">
            </div>
            <div class="col-5 col-md-3">
              <label class="form-label small fw-bold mb-1">Start</label>
              <input type="time" name="breaks[<?php echo $bi; ?>][start]" class="form-control form-control-sm" value="<?php echo h($b['start'] ?? ''); ?>">
            </div>
            <div class="col-5 col-md-3">
              <label class="form-label small fw-bold mb-1">End</label>
              <input type="time" name="breaks[<?php echo $bi; ?>][end]" class="form-control form-control-sm" value="<?php echo h($b['end'] ?? ''); ?>">
            </div>
            <div class="col-2 col-md-2">
              <button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="ttRemoveRow(this)" title="Remove break"><i class="bi bi-trash"></i></button>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="mt-3 d-flex justify-content-end">
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="ttAddBreak()"><i class="bi bi-plus-lg"></i> Add Break</button>
      </div>
    </div>
  </div>

  </div><!-- /step 5 -->

  <div class="tt-step-pane<?php echo $step === 6 ? ' active' : ''; ?>" data-step="6">
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div id="eventRows">
        <?php foreach (array_values($rawEvents) as $ei => $ev):
            $evDay = tt_day_code($ev['day'] ?? '') ?: 'MON'; ?>
          <div class="row g-2 align-items-end mb-2 tt-event-row">
            <div class="col-12 col-md-3">
              <label class="form-label small fw-bold mb-1">Event name</label>
              <input type="text" name="events[<?php echo $ei; ?>][name]" class="form-control form-control-sm" placeholder="Example: Religion" value="<?php echo h($ev['name'] ?? ''); ?>">
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small fw-bold mb-1">Day</label>
              <select name="events[<?php echo $ei; ?>][day]" class="form-select form-select-sm">
                <?php foreach (tt_day_labels() as $code => $label): ?>
                  <option value="<?php echo h($code); ?>"<?php echo $evDay === $code ? ' selected' : ''; ?>><?php echo h($label); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small fw-bold mb-1">Start</label>
              <input type="time" name="events[<?php echo $ei; ?>][start]" class="form-control form-control-sm" value="<?php echo h($ev['start'] ?? ''); ?>">
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small fw-bold mb-1">End</label>
              <input type="time" name="events[<?php echo $ei; ?>][end]" class="form-control form-control-sm" value="<?php echo h($ev['end'] ?? ''); ?>">
            </div>
            <div class="col-4 col-md-2">
              <div class="d-flex gap-1">
                <button type="button" class="btn btn-sm btn-outline-danger flex-fill" onclick="ttRemoveRow(this)" title="Remove event"><i class="bi bi-trash"></i></button>
                <button type="button" class="btn btn-sm btn-outline-secondary flex-fill" onclick="ttAddEvent()" title="Add event"><i class="bi bi-plus-lg"></i> Add Event</button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="text-muted small">An event takes the place of a session on the given day (for example: Friday worship).</div>
    </div>
  </div>

  </div><!-- /step 6 -->

  <div class="tt-step-pane<?php echo $step === 7 ? ' active' : ''; ?>" data-step="7">
  <?php if (!$classMap): ?>
    <div class="alert alert-info">There are no classes in this group. Choose another group in the <b>Level</b> step or add classes first.</div>
  <?php endif; ?>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="text-muted small">Set the number of periods for each subject.</div>
    <span class="badge rounded-pill text-bg-primary"><i class="bi bi-clock me-1"></i>Slots per stream: <?php echo (int)$capacity; ?></span>
  </div>
  <div class="row g-3">
    <?php foreach ($classMap as $cid => $c): $cid = (int)$cid; ?>
      <?php $subs = $classSubjects[$cid] ?? []; if (!$subs) continue; ?>
      <?php $streamsOfClass = $classStreams[$cid] ?? ['']; $tkey = $cid . '|'; ?>
      <div class="col-12 col-xl-6">
        <div class="card h-100 border-0 shadow-sm rounded-3 overflow-hidden">
          <div class="card-header border-0 d-flex flex-wrap justify-content-between align-items-center gap-2 py-2" style="background:linear-gradient(90deg,#eaf2ff,#f7fbff);">
            <div class="fw-bold text-primary small">
              <i class="bi bi-mortarboard-fill me-1"></i><?php echo h($c['name']); ?>
              <?php if (count($streamsOfClass) > 1): ?>
                <span class="text-muted fw-normal" style="font-size:.72rem;">&mdash; <?php echo h(implode(', ', $streamsOfClass)); ?></span>
              <?php endif; ?>
            </div>
            <div style="font-size:.72rem;">
              <?php if (count($streamsOfClass) > 1): ?>
                <?php foreach ($streamsOfClass as $stream): ?>
                  <span class="badge rounded-pill text-bg-light border mb-1"><?php echo h($stream !== '' ? $stream : 'All'); ?>: <span data-class-total="<?php echo h($tkey . $stream); ?>">0</span> / <?php echo (int)$capacity; ?></span>
                <?php endforeach; ?>
              <?php else: ?>
                <span class="badge rounded-pill text-bg-light border">Total: <span data-class-total="<?php echo h($tkey); ?>">0</span> / <?php echo (int)$capacity; ?></span>
              <?php endif; ?>
            </div>
          </div>
          <div class="row row-cols-1 row-cols-sm-2 g-0">
            <?php foreach ($subs as $s): $sid = (int)$s['id']; $val = (int)($reqValues[$cid][$sid][0] ?? 0); $names = []; $missing = false; $missingStreams = []; ?>
              <?php foreach ($streamsOfClass as $stream): $assigned = tt_assignment_for($assignMap, $cid, $sid, (string)$stream);
                    if ($assigned) $names[(string)$assigned['full_name']] = true; else { $missing = true; $missingStreams[] = (string)$stream; } endforeach; ?>
              <?php $missingLabel = 'No teacher';
                    if ($missingStreams && count($streamsOfClass) > 1) {
                        $missingLabel .= ' (' . implode(', ', array_filter($missingStreams, 'strlen')) . ')';
                    } ?>
              <div class="col p-2 border-bottom d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="flex-grow-1" style="min-width:0;">
                  <div class="fw-semibold text-truncate" style="font-size:.83rem;"><?php echo h($s['name']); ?></div>
                  <div class="small text-truncate">
                    <?php if (!$names): ?>
                      <span class="badge rounded-pill text-bg-warning"><?php echo h($missingLabel); ?></span>
                    <?php else: ?>
                      <span class="text-muted"><i class="bi bi-person-workspace me-1"></i><?php echo h(implode(' &middot; ', array_keys($names))); ?></span>
                      <?php if ($missing): ?> <span class="badge rounded-pill text-bg-warning"><?php echo h($missingLabel); ?></span><?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="d-flex flex-wrap gap-2 justify-content-end">
                  <?php if (count($streamsOfClass) > 1): ?>
                    <?php foreach ($streamsOfClass as $si => $stream): $sval = (int)($reqValues[$cid][$sid][$si] ?? 0); ?>
                      <div title="Periods per week for <?php echo h($stream !== '' ? $stream : $c['name']); ?>">
                        <div class="text-center text-muted small lh-1 mb-1"><?php echo h($stream !== '' ? $stream : 'All'); ?></div>
                        <input type="number" name="required[<?php echo $cid; ?>][<?php echo $sid; ?>][<?php echo (int)$si; ?>]"
                               class="form-control form-control-sm tt-req-input text-center" data-class="<?php echo h($tkey . $stream); ?>"
                               min="0" max="100" value="<?php echo $sval; ?>" style="width:64px;">
                      </div>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <input type="number" name="required[<?php echo $cid; ?>][<?php echo $sid; ?>]" class="form-control form-control-sm tt-req-input text-center" data-class="<?php echo h($tkey); ?>" min="0" max="100" value="<?php echo $val; ?>" style="width:70px;">
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="text-muted small mt-3">
    Defaults follow the official curriculum. Set 0 to drop a subject from a stream. The total for each stream must not exceed the available slots.
  </div>

  </div><!-- /step 7 -->

  <div class="tt-step-pane<?php echo $step === 8 ? ' active' : ''; ?>" data-step="8">
  <div class="card shadow-sm mb-3">
    <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span><i class="bi bi-eye"></i> Preview timetable</span>
      <?php if ($preview): ?><span class="badge text-bg-info">Preview only &mdash; not saved</span><?php endif; ?>
    </div>
    <div class="card-body">
      <?php if (!$preview): ?>
        <p class="mb-2">Generate a preview to see the timetable before saving. Nothing is saved until you click <b>Create Timetable</b>.</p>
        <button type="submit" name="action" value="preview" class="btn btn-primary fw-bold" onclick="return ttCheckAll()"<?php echo !$ready ? ' disabled' : ''; ?>>
          <i class="bi bi-eye"></i> Preview timetable
        </button>
      <?php else: ?>
        <div class="d-flex flex-wrap align-items-center gap-3 small mb-3">
          <span><b>Periods placed:</b> <?php echo (int)count($preview['entries']); ?></span>
          <span><b>Teacher clashes:</b> <?php echo (int)($previewClash['teacher'] ?? 0); ?></span>
          <span><b>Class/stream clashes:</b> <?php echo (int)($previewClash['stream'] ?? 0); ?></span>
          <span class="d-flex flex-wrap gap-2 ms-auto">
            <button type="submit" name="action" value="preview" class="btn btn-sm btn-outline-primary" onclick="return ttCheckAll()">
              <i class="bi bi-arrow-repeat"></i> Regenerate
            </button>
            <button type="submit" name="action" value="create" class="btn btn-sm btn-success fw-bold" onclick="return ttCheckAll()"<?php echo !$ready ? ' disabled' : ''; ?>>
              <i class="bi bi-calendar-check"></i> Create Timetable
            </button>
          </span>
        </div>
        <style><?php echo tt_css(); ?></style>
        <?php echo tt_render_table($previewMatrix); ?>
      <?php endif; ?>
    </div>
  </div>
  </div><!-- /step 8 -->
  </div><!-- /ttStepPanes -->

  <div class="card shadow-sm mb-4">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
        <a class="btn btn-outline-secondary" href="<?php echo h(url('teaching/timetable.php')); ?>">Cancel</a>
        <button type="submit" name="action" value="step" class="btn btn-outline-primary" id="ttBackBtn" onclick="return ttGoTab(ttStep - 1)"<?php echo $step === 1 ? ' disabled' : ''; ?>>
          <i class="bi bi-arrow-left"></i> Back
        </button>
        <button type="submit" name="action" value="step" class="btn btn-primary fw-bold<?php echo $step === 8 ? ' d-none' : ''; ?>" id="ttNextBtn" onclick="return ttGoNext()">
          Save &amp; Next <i class="bi bi-arrow-right"></i>
        </button>
        <button type="submit" name="action" value="preview" class="btn btn-success fw-bold<?php echo ($step === 8 && !$preview) ? '' : ' d-none'; ?>" id="ttPreviewBtn" onclick="return ttCheckAll()"<?php echo !$ready ? ' disabled' : ''; ?>>
          <i class="bi bi-eye"></i> Preview timetable
        </button>
        <button type="submit" name="action" value="create" class="btn btn-success fw-bold<?php echo ($step === 8 && $preview) ? '' : ' d-none'; ?>" id="ttCreateBtn" onclick="return ttCheckAll()"<?php echo !$ready ? ' disabled' : ''; ?>>
          <i class="bi bi-calendar-check"></i> Create Timetable
        </button>
      </div>
    </div>
  </div>
</form>

<script>
var breakSeq = <?php echo count($rawBreaks); ?>;
var eventSeq = <?php echo count($rawEvents); ?>;

/* Browser autosave identity (scoped per school + year + group). */
var ttSchoolId = <?php echo (int)$school_id; ?>;
var ttYearId = <?php echo (int)$year['id']; ?>;
var ttGroupKey = <?php echo json_encode((string)$group); ?>;
var ttDraftTime = <?php echo (int)($_SESSION[$draftKey]['time'] ?? 0); ?>;
var ttLocalKey = 'tt_new_local_' + ttSchoolId + '_' + ttYearId + '_' + ttGroupKey;

function ttRemoveRow(btn) {
  var row = btn.closest('.tt-break-row, .tt-event-row');
  if (row) row.remove();
  ttSaveLocalSoon();
}
function ttAddBreak() {
  var i = breakSeq++;
  var html = '<div class="row g-2 align-items-end mb-2 tt-break-row">'
    + '<div class="col-12 col-md-4"><label class="form-label small fw-bold mb-1">Name</label><input type="text" name="breaks[' + i + '][name]" class="form-control form-control-sm" placeholder="Example: Breakfast"></div>'
    + '<div class="col-5 col-md-3"><label class="form-label small fw-bold mb-1">Start</label><input type="time" name="breaks[' + i + '][start]" class="form-control form-control-sm" value="10:40"></div>'
    + '<div class="col-5 col-md-3"><label class="form-label small fw-bold mb-1">End</label><input type="time" name="breaks[' + i + '][end]" class="form-control form-control-sm" value="11:10"></div>'
    + '<div class="col-2 col-md-2"><button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="ttRemoveRow(this)"><i class="bi bi-trash"></i></button></div>'
    + '</div>';
  document.getElementById('breakRows').insertAdjacentHTML('beforeend', html);
  ttSaveLocalSoon();
}
function ttAddEvent() {
  var i = eventSeq++;
  var html = '<div class="row g-2 align-items-end mb-2 tt-event-row">'
    + '<div class="col-12 col-md-3"><label class="form-label small fw-bold mb-1">Event name</label><input type="text" name="events[' + i + '][name]" class="form-control form-control-sm" placeholder="Example: Religion"></div>'
    + '<div class="col-6 col-md-2"><label class="form-label small fw-bold mb-1">Day</label><select name="events[' + i + '][day]" class="form-select form-select-sm">'
    <?php foreach (tt_day_labels() as $code => $label): ?>
    + '<option value="<?php echo h($code); ?>"><?php echo h($label); ?></option>'
    <?php endforeach; ?>
    + '</select></div>'
    + '<div class="col-6 col-md-2"><label class="form-label small fw-bold mb-1">Start</label><input type="time" name="events[' + i + '][start]" class="form-control form-control-sm" value="13:20"></div>'
    + '<div class="col-6 col-md-2"><label class="form-label small fw-bold mb-1">End</label><input type="time" name="events[' + i + '][end]" class="form-control form-control-sm" value="14:00"></div>'
    + '<div class="col-4 col-md-2"><div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-danger flex-fill" onclick="ttRemoveRow(this)"><i class="bi bi-trash"></i></button><button type="button" class="btn btn-sm btn-outline-secondary flex-fill" onclick="ttAddEvent()"><i class="bi bi-plus-lg"></i> Add Event</button></div></div>'
    + '</div>';
  document.getElementById('eventRows').insertAdjacentHTML('beforeend', html);
  ttSaveLocalSoon();
}
function ttRecalc() {
  var cap = <?php echo (int)$capacity; ?>;
  var totals = {};
  document.querySelectorAll('.tt-req-input').forEach(function (inp) {
    var c = inp.dataset.class;
    var n = parseInt(inp.value, 10);
    if (isNaN(n) || n < 0) n = 0;
    totals[c] = (totals[c] || 0) + n;
  });
  document.querySelectorAll('[data-class-total]').forEach(function (el) {
    var t = totals[el.dataset.classTotal] || 0;
    el.textContent = t;
    el.classList.toggle('text-danger', t > cap);
  });
}
document.querySelectorAll('.tt-req-input').forEach(function (inp) { inp.addEventListener('input', ttRecalc); });
ttRecalc();

/* ---------- Step wizard (8 steps) ---------- */
var ttStep = <?php echo (int)$step; ?>;
var ttMaxStep = <?php echo (int)$maxStep; ?>;
var ttLastStep = 8;
var ttStepTitles = ['Info', 'Level', 'Streams', 'Basic settings', 'Breaks', 'Events', 'Required periods', 'Preview'];
var ttHasPreview = <?php echo $preview ? 'true' : 'false'; ?>;

function ttStepText(n) {
  return 'Step ' + n + ' of ' + ttLastStep + ' \u2014 ' + ttStepTitles[n - 1];
}

function ttSetStepInput(n) {
  var el = document.getElementById('ttStepInput');
  if (el) el.value = n;
}

function ttApplyUi(n) {
  n = Math.max(1, Math.min(ttLastStep, n));
  ttStep = n;
  document.querySelectorAll('#ttStepPanes > .tt-step-pane').forEach(function (p) {
    p.classList.toggle('active', parseInt(p.dataset.step, 10) === n);
  });
  document.querySelectorAll('#ttStepTabs .nav-link').forEach(function (b) {
    var s = parseInt(b.dataset.step, 10);
    b.classList.toggle('active', s === n);
    b.disabled = s > ttMaxStep;
  });
  var hint = document.getElementById('ttStepHint');
  if (hint) hint.textContent = ttStepText(n);
  var fh = document.getElementById('ttStepFooterHint');
  if (fh) fh.textContent = ttStepText(n);
  document.getElementById('ttBackBtn').disabled = (n === 1);
  document.getElementById('ttNextBtn').classList.toggle('d-none', n === ttLastStep);
  document.getElementById('ttPreviewBtn').classList.toggle('d-none', !(n === ttLastStep && !ttHasPreview));
  document.getElementById('ttCreateBtn').classList.toggle('d-none', !(n === ttLastStep && ttHasPreview));
}

function ttValidateStep(n) {
  var pane = document.querySelector('#ttStepPanes > .tt-step-pane[data-step="' + n + '"]');
  if (!pane) return true;
  var fields = pane.querySelectorAll('input, select, textarea');
  for (var i = 0; i < fields.length; i++) {
    if (fields[i].disabled) continue;
    if (!fields[i].checkValidity()) {
      if (ttStep !== n) ttApplyUi(n);
      var bad = fields[i];
      window.setTimeout(function () { bad.reportValidity(); }, 30);
      return false;
    }
  }
  return true;
}

function ttValidateAll() {
  for (var n = 1; n < ttLastStep; n++) {
    if (!ttValidateStep(n)) return false;
  }
  return true;
}

function ttGoTab(n) {
  n = parseInt(n, 10);
  if (isNaN(n) || n < 1 || n > ttLastStep) return false;
  if (n === ttStep) return false;                         // already on this step (do not refresh)
  if (n > ttMaxStep) return false;                        // forward is locked
  if (n > ttStep && !ttValidateStep(ttStep)) return false; // finish the current step first
  ttSetStepInput(n);
  return true;
}

function ttGoNext() {
  if (ttStep >= ttLastStep) return false;
  if (!ttValidateStep(ttStep)) return false;
  ttSetStepInput(ttStep + 1);
  return true;
}

function ttCheckAll() {
  return ttValidateAll();
}

document.getElementById('ttForm').addEventListener('submit', function (e) {
  // Enter key (no submit button): behave like Save & Next / Preview / Create.
  if (!e.submitter) {
    e.preventDefault();
    var btn = document.getElementById('ttNextBtn');
    if (ttStep === ttLastStep) {
      btn = ttHasPreview ? document.getElementById('ttCreateBtn') : document.getElementById('ttPreviewBtn');
    }
    if (btn) btn.click();
  }
});

ttApplyUi(ttStep);

/* ---------- Browser autosave: keep typed input across page refreshes ---------- */
var ttSaveTimer = null;

function ttClearLocal() {
  try { localStorage.removeItem(ttLocalKey); } catch (e) {}
}

function ttSaveLocal() {
  var form = document.getElementById('ttForm');
  if (!form) return;
  var skip = { year_id: 1, group: 1, csrf: 1, step: 1, action: 1 };
  var fields = {};
  form.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (el) {
    if (skip[el.name]) return; // server-driven / security fields
    var type = (el.type || '').toLowerCase();
    if (type === 'submit' || type === 'button' || type === 'reset' || type === 'image' || type === 'file') return;
    if (type === 'checkbox') { fields[el.name] = !!el.checked; }
    else if (type === 'radio') { if (el.checked) fields[el.name] = el.value; }
    else { fields[el.name] = el.value; }
  });
  var br = document.getElementById('breakRows');
  var ev = document.getElementById('eventRows');
  try {
    localStorage.setItem(ttLocalKey, JSON.stringify({
      t: Date.now(),
      fields: fields,
      breaks: br ? br.innerHTML : '',
      events: ev ? ev.innerHTML : '',
      breakSeq: breakSeq,
      eventSeq: eventSeq
    }));
  } catch (e) { /* storage full / disabled */ }
}

function ttSaveLocalSoon() {
  if (ttSaveTimer) clearTimeout(ttSaveTimer);
  ttSaveTimer = setTimeout(ttSaveLocal, 350);
}

function ttApplyLocal(data) {
  if (!data || !data.fields) return false;
  var form = document.getElementById('ttForm');
  if (!form) return false;
  var br = document.getElementById('breakRows');
  var ev = document.getElementById('eventRows');
  if (br && typeof data.breaks === 'string') br.innerHTML = data.breaks;
  if (ev && typeof data.events === 'string') ev.innerHTML = data.events;
  if (typeof data.breakSeq === 'number') breakSeq = data.breakSeq;
  if (typeof data.eventSeq === 'number') eventSeq = data.eventSeq;
  Array.prototype.forEach.call(form.elements, function (el) {
    if (!el.name || !(el.name in data.fields)) return;
    var v = data.fields[el.name];
    var type = (el.type || '').toLowerCase();
    if (type === 'checkbox') { el.checked = !!v; }
    else if (type === 'radio') { if (String(el.value) === String(v)) el.checked = true; }
    else if (el.tagName === 'SELECT') {
      for (var i = 0; i < el.options.length; i++) {
        if (String(el.options[i].value) === String(v)) { el.value = String(v); break; }
      }
    } else {
      el.value = (v === null || v === undefined) ? '' : v;
    }
  });
  return true;
}

function ttShowRestoredNote() {
  if (document.getElementById('ttLocalRestored')) return;
  var wrap = document.createElement('div');
  wrap.id = 'ttLocalRestored';
  wrap.className = 'modal fade';
  wrap.tabIndex = -1;
  wrap.setAttribute('aria-hidden', 'true');
  wrap.innerHTML =
    '<div class="modal-dialog modal-dialog-centered">' +
      '<div class="modal-content">' +
        '<div class="modal-header">' +
          '<h5 class="modal-title"><i class="bi bi-clock-history me-1"></i> Draft restored</h5>' +
          '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
        '</div>' +
        '<div class="modal-body">Your unsaved input was restored from this browser.</div>' +
        '<div class="modal-footer">' +
          '<button type="button" class="btn btn-outline-secondary" id="ttLocalDiscard">Discard</button>' +
          '<button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>' +
        '</div>' +
      '</div>' +
    '</div>';
  document.body.appendChild(wrap);
  wrap.querySelector('#ttLocalDiscard').addEventListener('click', function () { ttClearLocal(); window.location.reload(); });
  function showModal() {
    if (window.bootstrap && bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(wrap).show();
    else window.setTimeout(showModal, 50);
  }
  if (document.readyState === 'complete') showModal();
  else window.addEventListener('load', showModal);
}

(function ttInitLocalDraft() {
  var data = null;
  try { data = JSON.parse(localStorage.getItem(ttLocalKey) || 'null'); } catch (e) { data = null; }
  // Restore only if the browser copy is newer than the server draft (or no draft exists).
  if (data && data.fields && (!ttDraftTime || data.t > ttDraftTime * 1000)) {
    if (ttApplyLocal(data)) {
      ttRecalc();
      ttShowRestoredNote();
    }
  }

  var form = document.getElementById('ttForm');
  if (form) {
    form.addEventListener('input', ttSaveLocalSoon, true);
    form.addEventListener('change', ttSaveLocalSoon, true);
    // Once submitted, the server draft holds the values; clear the browser copy
    // so it can never override fresher server data after a redirect.
    form.addEventListener('submit', function () {
      if (ttSaveTimer) { clearTimeout(ttSaveTimer); ttSaveTimer = null; }
      ttClearLocal();
    }, true);
  }

  // "Start over" also clears the browser autosave.
  document.querySelectorAll('a[href*="reset=1"]').forEach(function (a) {
    a.addEventListener('click', ttClearLocal);
  });
})();
</script>

<?php layout_end(); ?>
