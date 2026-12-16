<?php
declare(strict_types=1);

function layout_feedback(): void
{
    ?>
<dialog class="feedback-dialog" id="feedback-dialog" aria-labelledby="feedback-title" aria-describedby="feedback-message">
    <form method="dialog">
        <span class="feedback-icon" aria-hidden="true"></span>
        <h2 id="feedback-title"></h2>
        <p id="feedback-message"></p>
        <button type="submit" autofocus>OK</button>
    </form>
</dialog>
<script defer src="<?= e(app_url('assets/js/feedback.js?v=' . filemtime(APP_ROOT . '/assets/js/feedback.js'))) ?>"></script>
    <?php
}

function layout_scripts(): void
{
    $scripts = [
        'lib/bootstrap/dist/js/bootstrap.bundle.min.js',
        'lib/jquery/dist/jquery.min.js',
        'lib/datatables.net/js/dataTables.min.js',
        'lib/datatables.net-bs5/js/dataTables.bootstrap5.min.js',
        'lib/chart.js/dist/chart.umd.js',
        'js/app.js?v=' . filemtime(APP_ROOT . '/assets/js/app.js'),
        'js/forms.js?v=' . filemtime(APP_ROOT . '/assets/js/forms.js'),
        'js/operations.js?v=' . filemtime(APP_ROOT . '/assets/js/operations.js'),
        'js/dialogs.js?v=' . filemtime(APP_ROOT . '/assets/js/dialogs.js'),
    ];
    foreach ($scripts as $script): ?>
        <script src="<?= e(app_url('assets/' . $script)) ?>" defer></script>
    <?php endforeach;
    ?>
</body>
</html>
    <?php
}

function layout_end(): void
{
    ?>
    </main>
</div>
<div class="toast-region" aria-live="polite" aria-atomic="false"></div>
<dialog class="record-dialog" id="record-dialog" aria-labelledby="record-dialog-title">
    <header class="dialog-heading"><h2 id="record-dialog-title" tabindex="-1">Record</h2>
        <button type="button" class="btn-close" data-dismiss-record aria-label="Close dialog"></button>
    </header>
    <div class="record-content page-content"></div>
    <div class="toast-region" aria-live="polite" aria-atomic="false"></div>
</dialog>
<dialog class="decision-dialog" id="decision-dialog" aria-labelledby="decision-title" aria-describedby="decision-detail">
    <form method="dialog">
        <h2 id="decision-title"></h2><p id="decision-detail"></p>
        <div class="decision-actions">
            <button type="submit" class="btn btn-light" value="cancel" autofocus>Cancel</button>
            <button type="submit" class="btn btn-primary" data-accept value="accept">Confirm</button>
        </div>
    </form>
</dialog>
    <?php
    layout_feedback();
    layout_scripts();
}
