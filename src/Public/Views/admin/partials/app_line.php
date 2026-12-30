<?php
/**
 * "Also create an app line" (XC_DM v087, Domain\Device\PairedLine), shared by
 * the admin and reseller MAG and Enigma2 windows: an ordinary line with a
 * username and password for apps, made with the device and paired to it.
 * Shown only while the device has no paired line and is no trial.
 *
 * In scope: $rAppLineHidden (bool), $language.
 */
if (!empty($rAppLineHidden)) {
    return;
}
?>
<div class="mb-6" id="app-line-block">
    <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" id="create_app_line" name="create_app_line" value="1">
        <label class="form-check-label" for="create_app_line"><?= $language::get('app_line_create'); ?></label>
    </div>
    <div class="form-text mb-2"><?= $language::get('app_line_help'); ?></div>
    <div class="row g-3 d-none" id="app-line-fields">
        <div class="col-md-6">
            <label class="form-label" for="app_username"><?= $language::get('app_line_username'); ?></label>
            <input type="text" class="form-control" id="app_username" name="app_username" maxlength="255" autocomplete="off" placeholder="<?= htmlspecialchars($language::get('app_line_generated'), ENT_QUOTES); ?>">
        </div>
        <div class="col-md-6">
            <label class="form-label" for="app_password"><?= $language::get('app_line_password'); ?></label>
            <input type="text" class="form-control" id="app_password" name="app_password" maxlength="255" autocomplete="off" placeholder="<?= htmlspecialchars($language::get('app_line_generated'), ENT_QUOTES); ?>">
        </div>
    </div>
</div>
<script>
(function() {
    var box = document.getElementById('create_app_line');
    var fields = document.getElementById('app-line-fields');
    if (!box || !fields) { return; }
    box.addEventListener('change', function() { fields.classList.toggle('d-none', !box.checked); });
    // A paired line picked in the window replaces the app line.
    var pair = document.getElementById('pair_id');
    if (pair && window.jQuery) {
        window.jQuery(function($) {
            $('#pair_id').on('change', function() {
                var picked = !!$(this).val();
                document.getElementById('app-line-block').classList.toggle('d-none', picked);
                if (picked) { box.checked = false; fields.classList.add('d-none'); }
            });
        });
    }
})();
</script>
