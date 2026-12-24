<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>

<header class="md:d-flex align-items-center justify-content-between py-4">
    <h2 class="text-3xl"><?= admin_ui($title) ?></h2>
    <a class="btn btn-default" href="<?= site_url('admin/settings') ?>"><?= admin_ui('nav_settings') ?></a>
</header>

<div class="card">
    <div class="card-body">
        <p class="mb-3"><?= admin_ui('export_json_instructions') ?></p>
        <p class="mb-2">
            <strong><?= admin_ui('menu_languages') ?>:</strong>
            <?php foreach ($languages as $language): ?>
                <span class="mr-2">
                    <?= esc($language['flag'] . ' ' . $language['native_label'] . ' (' . $language['language_code'] . ')') ?>
                    <?php if ((int) $language['sort_order'] === 1): ?>
                        <strong><?= admin_ui('default_language_label') ?></strong>
                    <?php endif; ?>
                </span>
            <?php endforeach; ?>
        </p>
        <p class="mb-2"><?= admin_ui('export_json_update_help') ?></p>
        <p class="mb-3"><?= admin_ui('export_json_category_help') ?></p>

        <?php if ($json === null): ?>
            <div class="alert alert-danger" role="alert">
                <div>
                    <p><?= esc(admin_ui('export_json_missing_categories', ['language' => strtoupper($defaultLanguage)])) ?></p>
                    <ul>
                        <?php foreach ($missingCategories as $id => $label): ?>
                            <li><a href="<?= site_url('admin/categories/' . $id . '/edit') ?>"><?= esc($label) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php else: ?>
            <label class="form-label" for="exportJsonText"><?= admin_ui('export_json_count', ['count' => $itemCount]) ?></label>
            <textarea id="exportJsonText" class="form-control mb-3" rows="22" dir="ltr" spellcheck="false" style="font-family: monospace;" readonly><?= esc($json) ?></textarea>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-primary" id="copyExportJson"><?= admin_ui('export_json_copy') ?></button>
                <button type="button" class="btn btn-default" id="downloadExportJson" data-filename="<?= esc($cafe['username'] . '-menu.json', 'attr') ?>"><?= admin_ui('export_json_download') ?></button>
                <a class="btn btn-default" href="<?= site_url('admin/settings/import-json') ?>"><?= admin_ui('export_json_import_edited') ?></a>
            </div>
            <p class="mt-2" id="exportJsonStatus" aria-live="polite"
               data-copied="<?= esc(admin_ui('export_json_copied'), 'attr') ?>"
               data-copy-failed="<?= esc(admin_ui('export_json_copy_failed'), 'attr') ?>"></p>
        <?php endif; ?>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const json = document.getElementById('exportJsonText');
    if (!json) {
        return;
    }
    const status = document.getElementById('exportJsonStatus');
    const download = document.getElementById('downloadExportJson');

    document.getElementById('copyExportJson').addEventListener('click', async function () {
        let copied = false;
        try {
            if (navigator.clipboard) {
                await navigator.clipboard.writeText(json.value);
                copied = true;
            }
        } catch (error) {
            copied = false;
        }

        if (!copied) {
            json.focus();
            json.select();
            try {
                copied = document.execCommand('copy');
            } catch (error) {
                copied = false;
            }
        }

        status.textContent = copied ? status.dataset.copied : status.dataset.copyFailed;
    });

    download.addEventListener('click', function () {
        const url = URL.createObjectURL(new Blob([json.value], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = download.dataset.filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 0);
    });
});
</script>
<?= $this->endSection() ?>
