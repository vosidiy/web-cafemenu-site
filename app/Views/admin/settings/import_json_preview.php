<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>

<header class="md:d-flex align-items-center justify-content-between py-4">
    <h2 class="text-3xl"><?= admin_ui($title) ?></h2>
    <a class="btn btn-default" href="<?= site_url('admin/settings/import-json') ?>"><?= admin_ui('import_json_back_to_edit') ?></a>
</header>

<div class="card my-4">
    <div class="card-body">
        <h3 class="text-xl mb-3"><?= admin_ui('import_json_preview_count', ['count' => count($preview['rows'])]) ?></h3>

        <p class="mb-2"><?= admin_ui('import_json_review_help') ?></p>
        <p class="mb-3">
            <span class="text-red">⚠ <?= admin_ui('import_json_attention_value') ?></span>
        </p>
        <form method="post" action="<?= site_url('admin/settings/import-json/confirm') ?>" id="confirmImportForm">
            <?= csrf_field() ?>
            <input type="hidden" name="import_token" value="<?= esc($importToken, 'attr') ?>">

            <?php if ($preview['groups'] !== []): ?>
                <h4 class="text-lg mb-2"><?= admin_ui('import_json_category_mapping') ?></h4>
                <div class="table-responsive mb-4">
                    <table class="table table-hover">
                        <thead class="table-light">
                            <tr>
                                <th><?= admin_ui('import_json_source_category') ?></th>
                                <th><?= admin_ui('import_json_review_category') ?></th>
                                <th><?= admin_ui('items_count') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($preview['groups'] as $index => $group): ?>
                                <?php $categoryReady = $preview['categories'][$group['category_id']]['is_active'] ?? false; ?>
                                <tr>
                                    <td class="<?= $categoryReady ? '' : 'text-red' ?>"><?= esc($group['source_name'] !== '' ? $group['source_name'] : admin_ui('import_json_value_missing')) ?></td>
                                    <td>
                                        <select class="form-select<?= $categoryReady ? '' : ' text-red' ?>" name="category_assignments[<?= $index ?>]" data-category-group="<?= $index ?>" aria-label="<?= esc(admin_ui('import_json_review_category'), 'attr') ?>">
                                            <option value="" data-ready="0" <?= $group['category_id'] === null ? 'selected' : '' ?>><?= admin_ui('uncategorized') ?></option>
                                            <?php foreach ($preview['categories'] as $categoryId => $category): ?>
                                                <?php $label = $category['name'] !== '' ? $category['name'] : '#' . $categoryId; ?>
                                                <option value="<?= $categoryId ?>" data-ready="<?= $category['is_active'] ? '1' : '0' ?>" <?= $group['category_id'] === $categoryId ? 'selected' : '' ?>>
                                                    <?= esc($label . ($category['is_active'] ? '' : ' (' . admin_ui('status_hidden') . ')')) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td><?= $group['count'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php
                $categoryLabel = static function (?int $id) use ($preview): string {
                    if ($id === null) {
                        return admin_ui('uncategorized');
                    }
                    $category = $preview['categories'][$id] ?? [];
                    $name = ($category['name'] ?? '') !== '' ? $category['name'] : '#' . $id;
                    return ! empty($category['is_active']) ? $name : $name . ' (' . admin_ui('status_hidden') . ')';
                };
            ?>
            <div class="table-responsive mb-3" style="max-height: 60vh; overflow: auto;">
                <table class="table table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th><?= admin_ui('import_json_action') ?></th>
                            <th><?= admin_ui('name') ?> / <?= admin_ui('description_label') ?></th>
                            <th><?= admin_ui('category_label') ?></th>
                            <th><?= admin_ui('price_label') ?> (<?= esc($cafe['currency_name']) ?>)</th>
                            <th><?= admin_ui('sort_order') ?></th>
                            <th><?= admin_ui('import_json_image_path') ?></th>
                            <th><?= admin_ui('import_json_warnings') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview['rows'] as $row): ?>
                            <?php
                                $item = $row['payload'];
                                $before = $row['before'];
                                $status = $row['field_status'] ?? [];
                                $category = $preview['categories'][$item['category_id']] ?? null;
                                $categoryChanged = $before !== null && $before['category_id'] !== $item['category_id'];
                                $otherChanges = $before !== null && (
                                    $row['translation_changes'] !== []
                                    || array_diff_key($before, ['category_id' => true]) !== array_diff_key($item, ['category_id' => true])
                                );
                            ?>
                            <tr<?php if ($before !== null): ?> data-before-category="<?= esc((string) $before['category_id'], 'attr') ?>" data-other-changes="<?= $otherChanges ? '1' : '0' ?>"<?php endif; ?>>
                                <td><?= $row['number'] ?></td>
                                <td>
                                    <?php if ($before === null): ?>
                                        <?= admin_ui('import_json_create') ?>
                                    <?php else: ?>
                                        <span data-update-action <?= $categoryChanged || $otherChanges ? '' : 'hidden' ?>><?= admin_ui('import_json_update') ?></span>
                                        <span data-unchanged-action <?= $categoryChanged || $otherChanges ? 'hidden' : '' ?>><?= admin_ui('import_json_unchanged') ?></span>
                                        <div class="text-sm">#<?= $row['source_id'] ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="min-width: 220px; overflow-wrap: anywhere;">
                                    <?php foreach ($preview['languages'] as $code): ?>
                                        <?php
                                            $translation = $row['translations'][$code] ?? null;
                                            $translationStatus = $status['translations'][$code] ?? [];
                                            $oldTranslation = $row['translation_changes'][$code]['before'] ?? null;
                                        ?>
                                        <div class="mb-2">
                                            <?php if ($translation === null): ?>
                                                <span class="text-red"><?= esc(strtoupper($code)) ?> · <?= admin_ui('import_json_translation_missing') ?></span>
                                            <?php else: ?>
                                                <strong class="<?= ! empty($translationStatus['name']) ? '' : 'text-red' ?>"><?= esc(strtoupper($code)) ?> · <?php if ($oldTranslation !== null && $oldTranslation['name'] !== $translation['name']): ?><del><?= esc($oldTranslation['name']) ?></del> → <?php endif; ?><?= esc($translation['name']) ?></strong>
                                                <div class="text-sm<?= ! empty($translationStatus['description']) ? '' : ' text-red' ?>">
                                                    <?php if (! in_array($oldTranslation['description'] ?? null, [null, ''], true) && $oldTranslation['description'] !== $translation['description']): ?>
                                                        <del><?= esc($oldTranslation['description']) ?></del> →
                                                    <?php endif; ?>
                                                    <?= ! in_array($translation['description'], [null, ''], true) ? esc($translation['description']) : admin_ui('description_label') . ' — ' . admin_ui('import_json_value_missing') ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </td>
                                <td<?php if ($row['group'] !== null): ?> data-assigned-category="<?= $row['group'] ?>"<?php endif; ?>>
                                    <?php if ($before !== null && $row['group'] !== null): ?>
                                        <span data-previous-category <?= $categoryChanged ? '' : 'hidden' ?>><del><?= esc($categoryLabel($before['category_id'])) ?></del> → </span>
                                    <?php endif; ?>
                                    <span data-proposed-category class="<?= ! empty($category['is_active']) ? '' : 'text-red' ?>"><?= esc($categoryLabel($item['category_id'])) ?></span>
                                </td>
                                <td class="<?= ! empty($status['price']) ? '' : 'text-red' ?>"><?php if ($before !== null && $before['price'] !== $item['price']): ?><del><?= esc($before['price']) ?></del> → <?php endif; ?><?= esc($item['price']) ?></td>
                                <td class="<?= ! empty($status['sort_order']) ? '' : 'text-red' ?>"><?php if ($before !== null && $before['sort_order'] !== $item['sort_order']): ?><del><?= $before['sort_order'] ?></del> → <?php endif; ?><?= $item['sort_order'] ?></td>
                                <td class="<?= ! empty($status['image_path']) ? '' : 'text-red' ?>" style="overflow-wrap: anywhere; min-width: 130px;"><?php if ($before !== null && $before['image_path'] !== $item['image_path']): ?><del><?= esc($before['image_path'] ?? admin_ui('import_json_value_missing')) ?></del> → <?php endif; ?><?= esc($item['image_path'] ?? admin_ui('import_json_value_missing')) ?></td>
                                <td style="min-width: 180px; overflow-wrap: anywhere;">
                                    <?php foreach ($row['warnings'] as $warning): ?>
                                        <p class="text-red text-sm mb-1">⚠️ <?= esc($warning) ?></p>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <a class="btn btn-default" href="<?= site_url('admin/settings/import-json') ?>"><?= admin_ui('import_json_back_to_edit') ?></a>
            <button type="submit" class="btn btn-primary" id="confirmImport"><?= admin_ui('import_json_confirm') ?></button>
        </form>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('confirmImportForm');
    const confirmButton = document.getElementById('confirmImport');
    if (!form || !confirmButton) {
        return;
    }

    function setCategoryColor(element, ready) {
        element.classList.toggle('text-red', !ready);
    }

    form.querySelectorAll('[data-category-group]').forEach(function (select) {
        select.addEventListener('change', function () {
            const option = select.options[select.selectedIndex];
            const ready = option.dataset.ready === '1';
            setCategoryColor(select, ready);
            form.querySelectorAll('[data-assigned-category="' + select.dataset.categoryGroup + '"]').forEach(function (cell) {
                const proposed = cell.querySelector('[data-proposed-category]');
                proposed.textContent = option.textContent.trim();
                setCategoryColor(proposed, ready);
                const row = cell.closest('tr');
                if (row.hasAttribute('data-before-category')) {
                    const categoryChanged = row.dataset.beforeCategory !== option.value;
                    const changed = categoryChanged || row.dataset.otherChanges === '1';
                    cell.querySelector('[data-previous-category]').hidden = !categoryChanged;
                    row.querySelector('[data-update-action]').hidden = !changed;
                    row.querySelector('[data-unchanged-action]').hidden = changed;
                }
            });
        });
    });

    form.addEventListener('submit', function (event) {
        if (confirmButton.disabled) {
            event.preventDefault();
            return;
        }
        confirmButton.disabled = true;
    });
});
</script>
<?= $this->endSection() ?>
