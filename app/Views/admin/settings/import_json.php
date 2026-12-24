<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>

<header class="md:d-flex align-items-center justify-content-between py-4">
    <h2 class="text-3xl"><?= admin_ui($title) ?></h2>
    <a class="btn btn-default" href="<?= site_url('admin/settings') ?>"><?= admin_ui('nav_settings') ?></a>
</header>

<div class="card">
    <div class="card-body">
        <p class="mb-3"><?= admin_ui('import_json_instructions') ?></p>
        <p class="mb-3"><?= admin_ui('import_json_id_help') ?></p>
        <p class="mb-3">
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

        <div class="row">
            <div class="md:col-7 mb-3">
                <form method="post" action="<?= site_url('admin/settings/import-json') ?>">
                    <?= csrf_field() ?>
                    <label class="form-label" for="jsonText"><?= admin_ui('import_json_text') ?></label>
                    <textarea id="jsonText" name="json_text" class="form-control mb-3" rows="20" dir="ltr" spellcheck="false" style="font-family: monospace;" required><?= esc($json) ?></textarea>
                    <button type="submit" class="btn btn-primary"><?= admin_ui('import_json_preview') ?></button>
                </form>
            </div>
            <div class="md:col-5 mb-3">
                <details open>
                    <summary class="font-semibold mb-2"><?= admin_ui('import_json_sample') ?></summary>
                    <p><?= admin_ui('import_json_sample_help') ?></p>
                    <?php
                        $example = [
                            [
                                'category_name' => 'Салаты',
                                'price' => 32000,
                                'image_path' => 'uploads/' . $cafe['username'] . '/salad.png',
                                'sort_order' => 0,
                                'translations' => [
                                    'ru' => ['name' => 'Оливье', 'description' => 'Классический салат.'],
                                    'en' => ['name' => 'Olivier Salad', 'description' => 'Classic salad.'],
                                    'uz' => ['name' => 'Olivye salati'],
                                ],
                            ],
                            [
                                'category_name' => 'Супы',
                                'price' => 38000,
                                'translations' => [
                                    'ru' => ['name' => 'Мастава'],
                                ],
                            ],
                        ];
                    ?>
                    <pre class="bg-secondary p-3 rounded mb-3" dir="ltr" style="max-height: 350px; overflow: auto;"><?= esc(json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                    <h6 class="font-semibold mb-2"><?= admin_ui('import_json_single_language_sample') ?></h6>
                    <?php
                        $singleLanguageExample = [
                            [
                                'category_name' => 'Салаты',
                                'price' => 32000,
                                'translations' => ['ru' => ['name' => 'Оливье']],
                            ],
                            [
                                'category_name' => 'Супы',
                                'price' => 38000,
                                'translations' => ['ru' => ['name' => 'Мастава']],
                            ],
                        ];
                    ?>
                    <pre class="bg-secondary p-3 rounded mb-3" dir="ltr" style="max-height: 350px; overflow: auto;"><?= esc(json_encode($singleLanguageExample, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                    <p class="mb-2"><?= admin_ui('import_json_defaults_help') ?></p>
                    <p><?= admin_ui('import_json_language_help') ?></p>
                </details>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
