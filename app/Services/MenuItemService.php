<?php

namespace App\Services;

use App\Models\MenuItemModel;
use Config\Database;
use Throwable;

class MenuItemService
{
    private array $errors = [];

    public function __construct(
        private readonly MenuItemModel $items = new MenuItemModel(),
        private readonly CafeLanguageService $cafeLanguages = new CafeLanguageService(),
        private readonly MenuItemTranslationService $translations = new MenuItemTranslationService(),
        private readonly CafeService $cafeService = new CafeService(),
    ) {
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function create(int $cafeId, array $payload): bool
    {
        return $this->insertItems($cafeId, [$payload], null);
    }

    public function createBatch(int $cafeId, array $payloads, array $expectedLanguages): bool
    {
        return $this->insertItems($cafeId, $payloads, $expectedLanguages);
    }

    private function insertItems(int $cafeId, array $payloads, ?array $expectedLanguages): bool
    {
        $this->errors = [];
        $db = Database::connect();
        if (! $db->transBegin()) {
            $this->errors = ['database' => 'Unable to start the menu item transaction.'];
            return false;
        }

        try {
            $languages = $this->cafeLanguages->getByCafe($cafeId);
            if ($expectedLanguages !== null && array_column($languages, 'language_code') !== $expectedLanguages) {
                $this->errors = ['languages' => 'Cafe languages changed. Preview the import again.'];
                $db->transRollback();
                return false;
            }

            foreach ($payloads as $payload) {
                if ($this->items->insert($this->extractBaseData($cafeId, $payload)) === false) {
                    $this->errors = $this->items->errors();
                    $db->transRollback();
                    return false;
                }

                $itemId = (int) $this->items->getInsertID();
                if (! $this->translations->syncForMenuItem($itemId, $languages, $payload['translations'] ?? [])) {
                    $this->errors = $this->translations->getErrors();
                    $db->transRollback();
                    return false;
                }
            }

            if ($expectedLanguages !== null) {
                $this->cafeService->touchMenuUpdatedAt($cafeId);
            }

            if ($db->transStatus() && $db->transCommit()) {
                return true;
            }
        } catch (Throwable $exception) {
            log_message('error', 'Menu item transaction failed: {message}', ['message' => $exception->getMessage()]);
        }

        $db->transRollback();
        $this->errors = ['database' => 'Unable to save menu items.'];
        return false;
    }

    public function update(array $item, array $payload): bool
    {
        $db = Database::connect();
        $db->transBegin();

        $baseData = $this->extractBaseData((int) $item['cafe_id'], $payload);

        if ($this->items->update((int) $item['id'], $baseData) === false) {
            $db->transRollback();
            $this->errors = $this->items->errors();

            return false;
        }

        $languages = $this->cafeLanguages->getByCafe((int) $item['cafe_id']);

        if (! $this->translations->syncForMenuItem((int) $item['id'], $languages, $payload['translations'] ?? [])) {
            $db->transRollback();
            $this->errors = $this->translations->getErrors();

            return false;
        }

        $db->transCommit();
        $this->errors = [];

        return true;
    }

    private function extractBaseData(int $cafeId, array $payload): array
    {
        return [
            'cafe_id'       => $cafeId,
            'category_id'   => $payload['category_id'],
            'price'         => $payload['price'],
            'image_path'    => $payload['image_path'] ?? null,
            'is_available'  => $payload['is_available'],
            'sort_order'    => $payload['sort_order'],
        ];
    }
}
