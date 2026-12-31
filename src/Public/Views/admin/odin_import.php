<?php

/**
 * Import from Odin (Bootstrap 5, XC_DM v094): 1. a backup in the import folder
 * (uploaded here in pieces, or copied there), 2. loaded into the migration
 * database and counted, 3. the groups to import and the options, 4. the job's
 * log. Actions: odin_import_upload, _load, _run, _status (admin Ajax).
 *
 * In scope: $rState (OdinImport::state()), $rRunning, $rFiles, $rDir, $rLog.
 */

use XcVm\Core\Util\LayoutRenderer;
use XcVm\Domain\Import\OdinImport;

$rStage = (string) ($rState['stage'] ?? 'idle');
$rCounts = (array) ($rState['counts'] ?? []);
$rLoaded = in_array($rStage, ['loaded', 'importing', 'done'], true) || ($rStage === 'failed' && ($rState['failed_step'] ?? '') === 'run');
$rGroupLabels = [];
foreach (array_keys(OdinImport::GROUPS) as $rGroup) {
    $rGroupLabels[$rGroup] = $language::get('odin_import_group_' . $rGroup);
}
?>

<div class="row">
    <div class="col-xl-5">
        <div class="card mb-6">
            <div class="card-header">
                <h5 class="card-title mb-1"><?= $language::get('odin_import'); ?></h5>
                <p class="mb-0 text-body-secondary"><?= $language::get('odin_import_intro'); ?></p>
            </div>
            <div class="card-body">
                <div class="alert alert-warning small mb-4"><?= $language::get('odin_import_replace_warning'); ?></div>

                <h6><?= $language::get('odin_import_step_file'); ?></h6>
                <div class="mb-3">
                    <label class="form-label" for="odin-upload"><?= $language::get('odin_import_upload'); ?></label>
                    <input type="file" class="form-control" id="odin-upload" accept=".sql,.gz" <?= $rRunning ? 'disabled' : ''; ?>>
                    <div class="progress mt-2 d-none" id="odin-upload-progress" style="height: 6px;"><div class="progress-bar" style="width: 0%"></div></div>
                    <div class="form-text"><?= sprintf($language::get('odin_import_upload_help'), htmlspecialchars($rDir, ENT_QUOTES)); ?></div>
                </div>
                <form id="odin-load-form">
                    <div class="input-group mb-2">
                        <select class="form-select" name="file" id="odin-file" <?= $rRunning ? 'disabled' : ''; ?>>
                            <?php if ($rFiles === []): ?>
                                <option value=""><?= $language::get('odin_import_no_files'); ?></option>
                            <?php endif; ?>
                            <?php foreach ($rFiles as $rFile): ?>
                                <option value="<?= htmlspecialchars($rFile['name'], ENT_QUOTES); ?>" <?= ($rState['file'] ?? '') === $rFile['name'] ? 'selected' : ''; ?>>
                                    <?= htmlspecialchars($rFile['name'], ENT_QUOTES); ?> — <?= number_format($rFile['size'] / 1048576, 1); ?> MB, <?= date('Y-m-d H:i', $rFile['time']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary" <?= $rRunning || $rFiles === [] ? 'disabled' : ''; ?>><?= $language::get('odin_import_load'); ?></button>
                    </div>
                    <div class="form-text mb-4"><?= $language::get('odin_import_load_help'); ?></div>
                </form>

                <form id="odin-run-form" class="<?= $rLoaded ? '' : 'd-none'; ?>">
                    <h6><?= $language::get('odin_import_step_groups'); ?></h6>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm align-middle mb-0">
                            <tbody>
                                <?php foreach ($rGroupLabels as $rGroup => $rLabel):
                                    $rCount = $rCounts[$rGroup] ?? null; ?>
                                    <tr>
                                        <td style="width: 2rem;">
                                            <input class="form-check-input odin-group" type="checkbox" name="groups[]" value="<?= $rGroup; ?>" id="g-<?= $rGroup; ?>" data-needs="<?= htmlspecialchars(implode(',', OdinImport::GROUPS[$rGroup]['needs']), ENT_QUOTES); ?>" <?= $rCount ? 'checked' : ''; ?> <?= $rCount === null ? 'disabled' : ''; ?>>
                                        </td>
                                        <td><label for="g-<?= $rGroup; ?>" class="mb-0"><?= htmlspecialchars($rLabel, ENT_QUOTES); ?></label></td>
                                        <td class="text-end text-body-secondary"><?= $rCount === null ? '—' : number_format((int) $rCount); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <h6><?= $language::get('odin_import_step_options'); ?></h6>
                    <?php foreach (OdinImport::OPTIONS as $rKey => $rDefault): ?>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" id="o-<?= $rKey; ?>" name="<?= $rKey; ?>" value="1" <?= $rDefault ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="o-<?= $rKey; ?>"><?= $language::get('odin_import_option_' . $rKey); ?></label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text mb-3"><?= $language::get('odin_import_servers_note'); ?></div>
                    <button type="submit" class="btn btn-danger" <?= $rRunning ? 'disabled' : ''; ?>><?= $language::get('odin_import_run'); ?></button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-xl-7">
        <div class="card mb-6">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h5 class="card-title mb-0"><?= $language::get('odin_import_progress'); ?></h5>
                <span class="badge bg-label-secondary" id="odin-stage"><?= htmlspecialchars($language::get('odin_import_stage_' . $rStage), ENT_QUOTES); ?></span>
            </div>
            <div class="card-body">
                <pre id="odin-log" class="small mb-0 p-3 bg-body-tertiary rounded" style="max-height: 32rem; overflow: auto; white-space: pre-wrap;"><?= htmlspecialchars($rLog, ENT_QUOTES); ?></pre>
            </div>
        </div>
    </div>
</div>

<?php
// The panel's footer: closes the shell and loads the menu and core scripts.
LayoutRenderer::renderFooter('admin');
?>
<script>
    (function() {
        var texts = <?= json_encode([
            'error' => $language::get('error_occured'),
            'confirm_run' => $language::get('odin_import_confirm_run'),
            'uploaded' => $language::get('odin_import_uploaded'),
            'stages' => [
                'idle' => $language::get('odin_import_stage_idle'),
                'loading' => $language::get('odin_import_stage_loading'),
                'loaded' => $language::get('odin_import_stage_loaded'),
                'importing' => $language::get('odin_import_stage_importing'),
                'done' => $language::get('odin_import_stage_done'),
                'failed' => $language::get('odin_import_stage_failed'),
            ],
            'odin_import_busy' => $language::get('odin_import_busy'),
            'odin_import_no_file' => $language::get('odin_import_no_file'),
            'odin_import_not_loaded' => $language::get('odin_import_not_loaded'),
            'odin_import_no_groups' => $language::get('odin_import_no_groups'),
            'odin_import_bad_name' => $language::get('odin_import_bad_name'),
            'odin_import_bad_offset' => $language::get('odin_import_upload_failed'),
            'odin_import_write_failed' => $language::get('odin_import_upload_failed'),
            'odin_import_upload_failed' => $language::get('odin_import_upload_failed'),
            'odin_import_no_folder' => $language::get('odin_import_upload_failed'),
        ]); ?>;
        var running = <?= $rRunning ? 'true' : 'false'; ?>;
        var lastStage = <?= json_encode($rStage); ?>;
        var startedHere = false;

        function post(action, fd) {
            return fetch('./api?action=' + action, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function(r) { return r.json(); });
        }

        function showError(r) {
            var msg = (r && r.error && texts[r.error]) ? texts[r.error] : texts.error;
            if (window.showError) { window.showError(msg); } else { window.alert(msg); }
        }

        // A group that needs another (devices need lines) ticks it too.
        document.querySelectorAll('.odin-group').forEach(function(box) {
            box.addEventListener('change', function() {
                if (!box.checked) { return; }
                (box.dataset.needs || '').split(',').filter(Boolean).forEach(function(need) {
                    var other = document.getElementById('g-' + need);
                    if (other && !other.disabled) { other.checked = true; }
                });
            });
        });

        // Upload in pieces of 6 MB: the panel takes requests up to 8 MB.
        var upload = document.getElementById('odin-upload');
        upload.addEventListener('change', function() {
            var file = upload.files[0];
            if (!file) { return; }
            var name = file.name.replace(/[^A-Za-z0-9._-]/g, '_');
            var size = 6 * 1024 * 1024, offset = 0;
            var bar = document.querySelector('#odin-upload-progress');
            bar.classList.remove('d-none');
            upload.disabled = true;
            function next() {
                var piece = file.slice(offset, offset + size);
                var fd = new FormData();
                fd.append('chunk', piece, 'chunk');
                fd.append('name', name);
                fd.append('offset', String(offset));
                fd.append('last', offset + piece.size >= file.size ? '1' : '');
                post('odin_import_upload', fd).then(function(r) {
                    if (!r || !r.result) { upload.disabled = false; showError(r); return; }
                    offset += piece.size;
                    bar.firstElementChild.style.width = Math.round(100 * offset / file.size) + '%';
                    if (offset < file.size) { next(); return; }
                    window.location.reload();
                }, function() { upload.disabled = false; showError(null); });
            }
            next();
        });

        document.getElementById('odin-load-form').addEventListener('submit', function(e) {
            e.preventDefault();
            post('odin_import_load', new FormData(this)).then(function(r) {
                if (r && r.result) { running = true; startedHere = true; poll(); } else { showError(r); }
            }, showError);
        });

        document.getElementById('odin-run-form').addEventListener('submit', function(e) {
            e.preventDefault();
            if (!window.confirm(texts.confirm_run)) { return; }
            post('odin_import_run', new FormData(this)).then(function(r) {
                if (r && r.result) { running = true; startedHere = true; poll(); } else { showError(r); }
            }, showError);
        });

        function poll() {
            fetch('./api?action=odin_import_status', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function(r) { return r.json(); })
                .then(function(r) {
                    var log = document.getElementById('odin-log');
                    log.textContent = r.log || '';
                    log.scrollTop = log.scrollHeight;
                    document.getElementById('odin-stage').textContent = texts.stages[r.stage] || r.stage;
                    if (r.running) { setTimeout(poll, 3000); return; }
                    if (startedHere || r.stage !== lastStage) { window.location.reload(); }
                }, function() { setTimeout(poll, 5000); });
        }
        if (running) { poll(); }
    })();
</script>
</body>

</html>
