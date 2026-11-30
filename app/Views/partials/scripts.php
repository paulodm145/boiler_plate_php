<?php
/**
 * Scripts de toda pagina com layout (admin e site): Bootstrap + os componentes
 * em public/assets/js/app (docs/componentes-js.md), todos com o nonce do CSP.
 * $extraScripts (opcional): caminhos em public/assets/js, ex. ['js/live-grid.js'].
 */
$appComponents = ['format', 'core', 'masks', 'datepicker', 'http', 'toast', 'dialog', 'forms'];
?>
<script nonce="<?= e(csp_nonce()) ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
<?php foreach ($appComponents as $appComponent): ?>
    <?php if (is_file(dirname(__DIR__, 3) . '/public/assets/js/app/' . $appComponent . '.js')): ?>
        <script nonce="<?= e(csp_nonce()) ?>" defer src="<?= e(\App\Helpers\Asset::url('js/app/' . $appComponent . '.js')) ?>"></script>
    <?php endif; ?>
<?php endforeach; ?>
<?php foreach ($extraScripts ?? [] as $extraScript): ?>
    <script nonce="<?= e(csp_nonce()) ?>" defer src="<?= e(\App\Helpers\Asset::url(preg_replace('#^/?(assets/)?#', '', $extraScript))) ?>"></script>
<?php endforeach; ?>
