<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/app.php';
$user = require_user(allowIncompleteProfile: true);
$required = !$user['profile_complete'];
$profile = row('SELECT COALESCE(u.first_name, e.first_name) first_name, u.middle_name,
    COALESCE(u.last_name, e.last_name) last_name, u.birthdate, u.sex, e.full_name employee
    FROM users u LEFT JOIN employees e ON e.id=u.employee_id WHERE u.id=?', [$user['id']]);
$error = '';
$invalid = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        save_my_profile($_POST);
        finish_action('', 'Your profile has been saved.');
    } catch (Throwable $exception) {
        $error = friendly_error($exception);
        $invalid = $exception instanceof InputError ? $exception->field : null;
        foreach (['first_name','middle_name','last_name','birthdate','sex'] as $key) {
            $profile[$key] = is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
        }
    }
}
$title = $required ? 'Complete your profile' : 'My profile';
layout_head($title);
?>
<body class="workspace profile-page">
<dialog open class="profile-dialog" <?= $required ? 'closedby="none"' : '' ?> aria-labelledby="profile-title" aria-describedby="profile-info">
    <header>
        <img src="<?= e(app_url('api/logo.php')) ?>" width="44" height="44" alt="CELCO">
        <div><strong>CELCO</strong><small><?= e($user['username']) ?> · <?= e($user['role_name']) ?></small></div>
    </header>
    <h1 id="profile-title"><?= e($title) ?></h1>
    <p id="profile-info">Your name will appear on documents you create, approve or post. Your birthdate and sex stay off documents and reports.</p>
    <?php if ($required && $profile['employee']): ?>
        <p>Linked employee <strong><?= e($profile['employee']) ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?><p class="alert alert-danger" role="alert" id="profile-error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" id="profile-form">
        <?= csrf_field() ?>
        <div class="profile-fields">
            <?php foreach (['first_name'=>['First name','given-name'], 'middle_name'=>['Middle name','additional-name'], 'last_name'=>['Last name','family-name'], 'birthdate'=>['Birthdate','bday']] as $key=>[$label,$autocomplete]): ?>
                <label class="field"><span><?= e($label) ?></span>
                    <input class="form-control" name="<?= e($key) ?>" autocomplete="<?= e($autocomplete) ?>"
                        <?= $key === 'birthdate' ? 'type="date" min="1000-01-01" max="' . date('Y-m-d', strtotime('yesterday')) . '"' : 'type="text" maxlength="100"' ?>
                        value="<?= e($profile[$key]) ?>" required <?= $invalid === $key ? 'aria-invalid="true" aria-describedby="profile-error"' : '' ?>>
                </label>
            <?php endforeach; ?>
            <label class="field"><span>Sex</span>
                <select class="form-select" name="sex" autocomplete="sex" required <?= $invalid === 'sex' ? 'aria-invalid="true" aria-describedby="profile-error"' : '' ?>>
                    <option value="">Select sex</option>
                    <?php foreach (PROFILE_SEXES as $sex): ?>
                        <option <?= $profile['sex'] === $sex ? 'selected' : '' ?>><?= e($sex) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="profile-preview" hidden><small>Document name</small><strong></strong></div>
    </form>
    <footer>
        <?php if ($required): ?>
            <form action="<?= e(app_url('auth/logout.php')) ?>" method="post"><?= csrf_field() ?><button class="btn btn-light">Sign out</button></form>
        <?php else: ?>
            <a class="btn btn-light" href="<?= e(app_url('')) ?>">Cancel</a>
        <?php endif; ?>
        <button type="submit" form="profile-form" class="btn btn-primary"><?= $required ? 'Save and continue' : 'Save changes' ?></button>
    </footer>
</dialog>
<script src="<?= e(app_url('assets/js/profile.js?v=' . filemtime(APP_ROOT . '/assets/js/profile.js'))) ?>"></script>
</body></html>
