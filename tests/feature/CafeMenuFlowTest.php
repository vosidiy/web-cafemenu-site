<?php

use App\Services\AdminUiTextCatalogService;
use App\Services\MenuImportService;
use App\Services\MenuExportService;
use App\Controllers\CategoryController;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Config\Database;

/**
 * @internal
 */
final class CafeMenuFlowTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private static bool $schemaReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        Services::resetSingle('qrCodeGenerator');

        $db = Database::connect('tests');

        if (! self::$schemaReady) {
            $this->createSchema($db);
            self::$schemaReady = true;
        }

        $db->table('admin')->emptyTable();
        $db->table('cafe_fee_translations')->emptyTable();
        $db->table('menu_item_translations')->emptyTable();
        $db->table('category_translations')->emptyTable();
        $db->table('cafe_languages')->emptyTable();
        $db->table('menu_items')->emptyTable();
        $db->table('categories')->emptyTable();
        $db->table('cafes')->emptyTable();

        $this->seedSuperAdmin($db);
    }

    public function testProtectedAdminRouteRedirectsGuests(): void
    {
        $result = $this->get('admin');

        $result->assertRedirect();
        $result->assertRedirectTo('login');
    }

    public function testJsonImportPreviewsAndConfirmsOnlyOnce(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $name = 'Olivier <Special> & "Fresh"';
        $description = '<b>Fresh & delicious</b>';
        $json = json_encode([
            [
                'category_name' => 'salads',
                'price' => 32000,
                'sort_order' => 0,
                'image_path' => 'uploads/importcafe/future-image.png',
                'is_available' => false,
                'available' => false,
                'id' => 999,
                'cafe_id' => 999,
                'unsupported' => ['ignored' => true],
                'translations' => [
                    'ru' => ['name' => 'Оливье'],
                    'en' => ['name' => $name, 'description' => $description],
                    'uz' => ['name' => 'Olivye salati'],
                ],
            ],
            [
                'category_name' => 'Unknown category',
                'price' => null,
                'image_path' => 'uploads/anothercafe/image.png',
                'translations' => ['en' => ['name' => 'Soup', 'description' => 'Hot soup']],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->withSession($session)->post('admin/settings/import-json', [
            'json_text' => $json,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json/preview');

        $preview = $this->withSession()->get('admin/settings/import-json/preview');
        $preview->assertStatus(200);
        $preview->assertSee('Confirm Import');
        $preview->assertSee('Missing or invalid price replaced with 1.');
        $preview->assertSee('Edit JSON');
        $html = (string) $preview->response()->getBody();
        $this->assertStringNotContainsString('name="json_text"', $html);
        $this->assertStringContainsString(esc($name), $html);
        $this->assertStringContainsString(esc($description), $html);
        $this->assertStringNotContainsString($description, $html);
        $this->assertStringNotContainsString('text-green', $html);
        $this->assertStringNotContainsString('<th>Status</th>', $html);
        $this->assertStringContainsString('class="">32000.00</td>', $html);
        $this->assertSame(2, substr_count($html, '>Edit JSON</a>'));
        $this->assertStringContainsString('class="text-red">1.00</td>', $html);
        $this->assertStringContainsString('class="text-red">RU · Soup</strong>', $html);
        $this->assertSame(0, $db->table('menu_items')->countAllResults());
        $row = $_SESSION['menu_import_preview']['preview']['rows'][0];
        foreach (['id', 'is_available', 'available', 'cafe_id', 'unsupported'] as $key) {
            $this->assertArrayNotHasKey($key, $row['payload']);
        }
        $this->assertArrayNotHasKey('is_available', $row['field_status']);
        $token = $_SESSION['menu_import_preview']['token'];
        $this->withSession()->get('admin/settings/import-json/preview')->assertStatus(200);
        $this->assertSame($token, $_SESSION['menu_import_preview']['token']);

        $confirmed = $this->withSession()->post('admin/settings/import-json/confirm', [
            'import_token' => $token,
            csrf_token() => csrf_hash(),
        ]);
        $confirmed->assertRedirectTo('admin');
        $confirmed->assertSessionHas('success', 'Import complete. Created 2, updated 0, unchanged 0.');

        $items = $db->table('menu_items')->orderBy('id')->get()->getResultArray();
        $this->assertCount(2, $items);
        $this->assertSame([1, 1], array_map('intval', array_column($items, 'is_available')));
        $this->assertSame([1, 1], array_map('intval', array_column($items, 'cafe_id')));
        $this->assertSame(11, (int) $items[0]['category_id']);
        $this->assertSame(0, (int) $items[0]['sort_order']);
        $this->assertSame('uploads/importcafe/future-image.png', $items[0]['image_path']);
        $this->assertNull($items[1]['category_id']);
        $this->assertNull($items[1]['image_path']);
        $this->assertSame(1.0, (float) $items[1]['price']);
        $this->assertSame(100, (int) $items[1]['sort_order']);

        $translations = $db->table('menu_item_translations')
            ->where('menu_item_id', $items[1]['id'])
            ->orderBy('language_code')
            ->get()->getResultArray();
        $this->assertSame(['en', 'ru'], array_column($translations, 'language_code'));
        $this->assertSame(['Soup', 'Soup'], array_column($translations, 'name'));
        $this->assertSame(['Hot soup', 'Hot soup'], array_column($translations, 'description'));
        $this->assertSame(4, $db->table('menu_item_translations')->countAllResults());
        $this->assertNotSame('2000-01-01 00:00:00', $db->table('cafes')->where('id', 1)->get()->getRowArray()['menu_updated_at']);

        $edit = $this->withSession()->get('admin/menu-items/' . $items[0]['id'] . '/edit');
        $edit->assertStatus(200);
        $this->assertStringContainsString('value="' . esc($name) . '"', (string) $edit->response()->getBody());

        $this->withSession()->post('admin/settings/import-json/confirm', [
            'import_token' => $token,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json');
        $this->assertSame(2, $db->table('menu_items')->countAllResults());
    }

    public function testJsonImportPreviewCanReturnToEditAndShowInvalidJson(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $json = '[{"price":32000,"translations":{"ru":{"name":"Оливье"}}}]';
        $entry = $this->withSession($session)->get('admin/settings/import-json');
        $entry->assertStatus(200);
        $entry->assertSee('Single-language JSON example');
        $this->assertStringNotContainsString('is_available', (string) $entry->response()->getBody());
        $this->assertStringNotContainsString('id="confirmImport"', (string) $entry->response()->getBody());

        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => $json,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json/preview');
        $token = $_SESSION['menu_import_preview']['token'];

        $preview = $this->withSession()->get('admin/settings/import-json/preview');
        $preview->assertSee('Missing translation');
        $entry = $this->withSession()->get('admin/settings/import-json');
        $this->assertStringContainsString(esc($json), (string) $entry->response()->getBody());
        $this->assertArrayNotHasKey('menu_import_preview', $_SESSION);

        $this->withSession()->post('admin/settings/import-json/confirm', [
            'import_token' => $token,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json');
        $this->assertSame(0, $db->table('menu_items')->countAllResults());

        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => '[invalid',
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json');
        $this->assertArrayNotHasKey('menu_import_preview', $_SESSION);
        $entry = $this->withSession()->get('admin/settings/import-json');
        $entry->assertSee('Invalid JSON.');
        $this->assertStringContainsString('name="json_text"', (string) $entry->response()->getBody());
        $this->assertStringContainsString('[invalid', (string) $entry->response()->getBody());
        $this->assertStringNotContainsString('id="confirmImport"', (string) $entry->response()->getBody());

        $invalidItem = '[{"translations":{}}]';
        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => $invalidItem,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json');
        $entry = $this->withSession()->get('admin/settings/import-json');
        $entry->assertSee('At least one translation must contain a name');
        $this->assertStringContainsString(esc($invalidItem), (string) $entry->response()->getBody());

        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => $json,
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json/preview');
        $this->withSession()->get('admin/settings/import-json/preview')->assertSee('Confirm Import');
        $this->assertSame(0, $db->table('menu_items')->countAllResults());

        unset($_SESSION['menu_import_preview']['preview']['version']);
        $this->withSession()->get('admin/settings/import-json/preview')->assertRedirectTo('admin/settings/import-json');
        $stale = $this->withSession()->get('admin/settings/import-json');
        $stale->assertSee('The preview is no longer valid.');
        $this->assertStringContainsString(esc($json), (string) $stale->response()->getBody());
    }

    public function testJsonImportRejectsInvalidInputAndForeignCategoryAssignment(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $db->table('cafes')->insert([
            'id' => 2,
            'username' => 'anothercafe',
            'phone' => '12345',
            'person_name' => 'Manager',
            'password_hash' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $db->table('categories')->insert(['id' => 22, 'cafe_id' => 2]);
        $db->table('category_translations')->insert([
            'category_id' => 22, 'language_code' => 'en', 'name' => 'Private category',
        ]);
        $service = new MenuImportService();
        $cafe = ['id' => $session['cafe_id'], 'username' => $session['username']];

        $this->assertNotEmpty($service->preview($cafe, '[invalid')['errors']);
        $this->assertNotEmpty($service->preview($cafe, '[{"translations":{}}]')['errors']);
        $preview = $service->preview($cafe, '[{"category_name":"Private category","translations":{"ru":{"name":"Мастава"}}}]');
        $this->assertSame([], $preview['errors']);
        $this->assertNull($preview['rows'][0]['payload']['category_id']);

        try {
            $service->confirm($cafe, $preview, [0 => '22']);
            $this->fail('Import accepted a category owned by another cafe.');
        } catch (DomainException) {
            $this->assertSame(0, $db->table('menu_items')->countAllResults());
        }
    }

    public function testJsonImportBatchRollsBackWhenAnItemFails(): void
    {
        $db = Database::connect('tests');
        $this->seedImportCafe();
        helper('menu');
        $db->table('menu_items')->insert(['id' => 101, 'cafe_id' => 1, 'price' => '3.00']);
        $service = new MenuImportService();
        $cafe = ['id' => 1, 'username' => 'importcafe'];
        $preview = $service->preview(
            $cafe,
            '[{"id":101,"price":9},{"translations":{"ru":{"name":"Blocked item"}}}]',
        );
        $this->assertSame([], $preview['errors']);
        $db->query("CREATE TRIGGER block_import_translation BEFORE INSERT ON menu_item_translations
            BEGIN SELECT RAISE(ABORT, 'Import write failure'); END");

        try {
            $service->confirm($cafe, $preview, []);
            $this->fail('Import committed after a translation insert failed.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $db->resetTransStatus();
            $db->query('DROP TRIGGER block_import_translation');
        }

        $this->assertSame(1, $db->table('menu_items')->countAllResults());
        $this->assertSame(3.0, (float) $db->table('menu_items')->where('id', 101)->get()->getRowArray()['price']);
        $this->assertSame(0, $db->table('menu_item_translations')->countAllResults());
        $this->assertSame('2000-01-01 00:00:00', $db->table('cafes')->where('id', 1)->get()->getRowArray()['menu_updated_at']);
    }

    public function testJsonExportAndMixedImportRoundTrip(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $db->table('menu_items')->insertBatch([
            [
                'id' => 101, 'cafe_id' => 1, 'category_id' => 11, 'price' => '32000.00',
                'image_path' => 'uploads/importcafe/salad.png', 'sort_order' => 4, 'is_available' => 0,
            ],
            [
                'id' => 102, 'cafe_id' => 1, 'category_id' => null, 'price' => '38000.00',
                'image_path' => null, 'sort_order' => 5, 'is_available' => 1,
            ],
        ]);
        $db->table('menu_item_translations')->insertBatch([
            ['id' => 201, 'menu_item_id' => 101, 'language_code' => 'ru', 'name' => 'Оливе', 'description' => 'Салат с говядиной'],
            ['id' => 202, 'menu_item_id' => 101, 'language_code' => 'uz', 'name' => 'Olivye', 'description' => 'Salat'],
            ['id' => 203, 'menu_item_id' => 102, 'language_code' => 'ru', 'name' => 'Мастава', 'description' => null],
        ]);
        $db->table('cafes')->insert([
            'id' => 2, 'username' => 'anothercafe', 'phone' => '12345',
            'person_name' => 'Manager', 'password_hash' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $db->table('menu_items')->insert(['id' => 103, 'cafe_id' => 2, 'price' => '6.00']);

        $foreignItem = $db->table('menu_items')->where('id', 103)->get()->getRowArray();
        $originalItem = $db->table('menu_items')->where('id', 101)->get()->getRowArray();
        $export = $this->withSession($session)->get('admin/settings/export-json');
        $export->assertStatus(200);
        $export->assertSee('Copy JSON');
        $export->assertSee('Download JSON');
        $body = (string) $export->response()->getBody();
        $this->assertSame(1, preg_match('/<textarea[^>]*id="exportJsonText"[^>]*>(.*?)<\/textarea>/s', $body, $match));
        $items = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([101, 102], array_column($items, 'id'));
        $this->assertSame('Салаты', $items[0]['category_name']);
        $this->assertNull($items[1]['category_name']);
        $this->assertArrayNotHasKey('category_id', $items[0]);
        $this->assertArrayNotHasKey('is_available', $items[0]);
        $this->assertSame(['name' => '', 'description' => ''], $items[0]['translations']['en']);
        $this->assertArrayNotHasKey('uz', $items[0]['translations']);
        $this->assertSame('uploads/importcafe/salad.png', $items[0]['image_path']);

        $entry = $this->withSession()->get('admin/settings/import-json');
        $this->assertStringNotContainsString('name="import_mode"', (string) $entry->response()->getBody());

        $items = [
            [
                'id' => '101',
                'translations' => [
                    'ru' => ['name' => 'Оливье', 'description' => ''],
                    'en' => ['name' => 'Olivier <Salad>', 'description' => 'Classic salad'],
                    'uz' => ['name' => 'Ignored translation'],
                ],
                'is_available' => true,
            ],
            [
                'id' => 102, 'category_name' => ' Salads ', 'price' => 42000, 'sort_order' => -5,
                'image_path' => 'uploads/importcafe/soup.png',
            ],
            ['id' => 103, 'translations' => ['ru' => ['name' => 'Foreign source ID']]],
            ['id' => 999, 'translations' => ['ru' => ['name' => 'Unknown source ID']]],
            ['translations' => ['ru' => ['name' => 'No source ID']]],
        ];
        $json = json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => $json, csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json/preview');
        $preview = $this->withSession()->get('admin/settings/import-json/preview');
        $preview->assertSee('Confirm Import');
        $preview->assertSee('Update');
        $preview->assertSee('Add new');
        $preview->assertSee('Language uz is disabled.');
        $this->assertStringContainsString(esc('Olivier <Salad>'), (string) $preview->response()->getBody());
        $this->assertSame('Оливе', $db->table('menu_item_translations')->where('id', 201)->get()->getRowArray()['name']);
        $this->assertSame(3, $db->table('menu_items')->countAllResults());

        $edit = $this->withSession()->get('admin/settings/import-json');
        $this->assertStringContainsString(esc($json), (string) $edit->response()->getBody());

        $this->withSession()->post('admin/settings/import-json', [
            'json_text' => $json, csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json/preview');
        $confirmed = $this->withSession()->post('admin/settings/import-json/confirm', [
            'import_token' => $_SESSION['menu_import_preview']['token'], csrf_token() => csrf_hash(),
        ]);
        $confirmed->assertRedirectTo('admin');
        $confirmed->assertSessionHas('success', 'Import complete. Created 3, updated 2, unchanged 0.');

        $this->assertSame(6, $db->table('menu_items')->countAllResults());
        $this->assertSame($originalItem, $db->table('menu_items')->where('id', 101)->get()->getRowArray());
        $this->assertSame($foreignItem, $db->table('menu_items')->where('id', 103)->get()->getRowArray());
        $this->assertSame(0, $db->table('menu_items')->where('id', 999)->countAllResults());
        $newItems = $db->table('menu_items')->where('cafe_id', 1)->where('id >', 103)->get()->getResultArray();
        $this->assertCount(3, $newItems);
        $this->assertSame([1, 1, 1], array_map('intval', array_column($newItems, 'is_available')));

        $updated = $db->table('menu_items')->where('id', 102)->get()->getRowArray();
        $this->assertSame(11, (int) $updated['category_id']);
        $this->assertSame(42000.0, (float) $updated['price']);
        $this->assertSame(-5, (int) $updated['sort_order']);
        $this->assertSame('uploads/importcafe/soup.png', $updated['image_path']);
        $ru = $db->table('menu_item_translations')->where('id', 201)->get()->getRowArray();
        $this->assertSame('Оливье', $ru['name']);
        $this->assertNull($ru['description']);
        $en = $db->table('menu_item_translations')->where('menu_item_id', 101)->where('language_code', 'en')->get()->getRowArray();
        $this->assertSame('Olivier <Salad>', $en['name']);
        $this->assertSame('Olivye', $db->table('menu_item_translations')->where('id', 202)->get()->getRowArray()['name']);
        $this->assertSame('Мастава', $db->table('menu_item_translations')->where('id', 203)->get()->getRowArray()['name']);
        $this->assertNotSame('2000-01-01 00:00:00', $db->table('cafes')->where('id', 1)->get()->getRowArray()['menu_updated_at']);

        $service = new MenuImportService();
        $cafe = ['id' => 1, 'username' => 'importcafe'];
        $clear = $service->preview($cafe, '[{"id":102,"category_name":null,"image_path":null,"translations":{"ru":{"description":"Only edit the description"}}}]');
        $this->assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 0], $service->confirm($cafe, $clear, []));
        $cleared = $db->table('menu_items')->where('id', 102)->get()->getRowArray();
        $this->assertNull($cleared['category_id']);
        $this->assertNull($cleared['image_path']);
        $mastava = $db->table('menu_item_translations')->where('id', 203)->get()->getRowArray();
        $this->assertSame('Мастава', $mastava['name']);
        $this->assertSame('Only edit the description', $mastava['description']);

        $db->table('cafes')->where('id', 1)->update(['menu_updated_at' => '2000-01-01 00:00:00']);
        $db->table('categories')->insert(['id' => 12, 'cafe_id' => 1]);
        $db->table('category_translations')->insert([
            'category_id' => 12, 'language_code' => 'ru', 'name' => 'Салаты',
        ]);
        $roundTrip = (new MenuExportService())->build(1)['items'];
        $same = $service->preview($cafe, json_encode($roundTrip, JSON_THROW_ON_ERROR));
        $this->assertSame([], $same['errors']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 5], $service->confirm($cafe, $same, []));
        $this->assertSame(11, (int) $db->table('menu_items')->where('id', 101)->get()->getRowArray()['category_id']);
        $this->assertSame('2000-01-01 00:00:00', $db->table('cafes')->where('id', 1)->get()->getRowArray()['menu_updated_at']);
    }

    public function testJsonExportRequiresDefaultNameForAssignedCategories(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $db->table('categories')->insertBatch([
            ['id' => 12, 'cafe_id' => 1],
            ['id' => 13, 'cafe_id' => 1],
        ]);
        $db->table('category_translations')->insert([
            'category_id' => 12, 'language_code' => 'en', 'name' => 'Soups <Special>',
        ]);
        $db->table('menu_items')->insert(['cafe_id' => 1, 'category_id' => 12, 'price' => '6.00', 'is_available' => 0]);
        $blocked = $this->withSession($session)->get('admin/settings/export-json');
        $blocked->assertStatus(200);
        $blocked->assertSee('Add a category name in the default menu language (RU)');
        $body = (string) $blocked->response()->getBody();
        $this->assertStringContainsString('/admin/categories/12/edit', $body);
        $this->assertStringContainsString(esc('Soups <Special>'), $body);
        $this->assertStringNotContainsString('id="exportJsonText"', $body);
        $this->assertStringNotContainsString('/admin/categories/13/edit', $body);

        $db->table('category_translations')->insert([
            'category_id' => 12, 'language_code' => 'ru', 'name' => 'Супы',
        ]);
        $this->withSession()->get('admin/settings/export-json')->assertSee('Download JSON');
    }

    public function testJsonImportUpdateRejectsIdsAndRollsBackOnStaleTranslation(): void
    {
        $db = Database::connect('tests');
        $session = $this->seedImportCafe();
        $db->table('menu_items')->insertBatch([
            ['id' => 101, 'cafe_id' => 1, 'price' => '3.00'],
            ['id' => 102, 'cafe_id' => 1, 'price' => '4.00'],
        ]);
        $db->table('menu_item_translations')->insertBatch([
            ['id' => 201, 'menu_item_id' => 101, 'language_code' => 'ru', 'name' => 'Первая'],
            ['id' => 202, 'menu_item_id' => 102, 'language_code' => 'ru', 'name' => 'Вторая'],
        ]);
        $db->table('cafes')->insert([
            'id' => 2, 'username' => 'anothercafe', 'phone' => '12345',
            'person_name' => 'Manager', 'password_hash' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $db->table('menu_items')->insert(['id' => 103, 'cafe_id' => 2, 'price' => '6.00']);

        $service = new MenuImportService();
        $cafe = ['id' => 1, 'username' => 'importcafe'];
        foreach ([
            '[{"id":false,"translations":{"ru":{"name":"Changed"}}}]',
            '[{"id":-1,"translations":{"ru":{"name":"Changed"}}}]',
            '[{"id":101,"translations":{}},{"id":101,"translations":{}}]',
            '[{"id":101,"translations":{"en":{"description":"Missing name"}}}]',
        ] as $invalid) {
            $this->assertNotEmpty($service->preview($cafe, $invalid)['errors']);
        }

        $invalid = '[{"id":"invalid","translations":{"ru":{"name":"Changed"}}}]';
        $this->withSession($session)->post('admin/settings/import-json', [
            'json_text' => $invalid, csrf_token() => csrf_hash(),
        ])->assertRedirectTo('admin/settings/import-json');
        $entry = $this->withSession()->get('admin/settings/import-json');
        $entry->assertSee('An item ID must be a positive whole number.');
        $this->assertStringContainsString(esc($invalid), (string) $entry->response()->getBody());

        $preview = $service->preview(
            $cafe,
            '[{"id":101,"translations":{"ru":{"name":"First correction"}}},{"id":102,"translations":{"ru":{"name":"Second correction"}}}]',
        );
        $this->assertSame([], $preview['errors']);

        $db->table('menu_item_translations')->where('id', 202)->update(['name' => 'Manual edit']);
        try {
            $service->confirm($cafe, $preview, []);
            $this->fail('Import overwrote a translation edited after preview.');
        } catch (DomainException) {
            $this->assertSame('Первая', $db->table('menu_item_translations')->where('id', 201)->get()->getRowArray()['name']);
            $this->assertSame('Manual edit', $db->table('menu_item_translations')->where('id', 202)->get()->getRowArray()['name']);
            $this->assertSame('2000-01-01 00:00:00', $db->table('cafes')->where('id', 1)->get()->getRowArray()['menu_updated_at']);
        }

        $newItem = $service->preview($cafe, '[{"id":104,"translations":{"ru":{"name":"New item"}}}]');
        $db->table('menu_items')->insert(['id' => 104, 'cafe_id' => 1, 'price' => '7.00']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('preview is no longer valid');
        $service->confirm($cafe, $newItem, []);
    }

    private function seedImportCafe(): array
    {
        $db = Database::connect('tests');
        $db->table('cafes')->insert([
            'id' => 1,
            'username' => 'importcafe',
            'phone' => '12345',
            'person_name' => 'Manager',
            'password_hash' => password_hash('password', PASSWORD_DEFAULT),
            'menu_updated_at' => '2000-01-01 00:00:00',
        ]);
        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 2],
        ]);
        $db->table('categories')->insert(['id' => 11, 'cafe_id' => 1]);
        $db->table('category_translations')->insertBatch([
            ['category_id' => 11, 'language_code' => 'ru', 'name' => 'Салаты'],
            ['category_id' => 11, 'language_code' => 'en', 'name' => 'Salads'],
        ]);

        return ['cafe_id' => 1, 'username' => 'importcafe', 'admin_language' => 'en'];
    }

    public function testNewCategoryAndMenuItemFormsDefaultSortOrderTo100(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);
        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $session = [
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ];

        $categoryForm = $this->withSession($session)->get('admin/categories/new');
        $menuItemForm = $this->withSession($session)->get('admin/menu-items/new');

        $categoryForm->assertStatus(200);
        $menuItemForm->assertStatus(200);

        $this->assertStringContainsString('name="sort_order" class="form-control" value="100"', (string) $categoryForm->response()->getBody());
        $this->assertStringContainsString('name="sort_order" class="form-control" value="100"', (string) $menuItemForm->response()->getBody());
    }

    public function testEditCategoryAndMenuItemFormsKeepStoredSortOrder(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);
        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);
        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 7,
            'is_active'  => 1,
        ]);
        $db->table('menu_items')->insert([
            'id'           => 1,
            'cafe_id'      => 1,
            'category_id'  => 1,
            'price'        => '12.00',
            'is_available' => 1,
            'sort_order'   => 9,
        ]);

        $session = [
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ];

        $categoryForm = $this->withSession($session)->get('admin/categories/1/edit');
        $menuItemForm = $this->withSession($session)->get('admin/menu-items/1/edit');

        $categoryForm->assertStatus(200);
        $menuItemForm->assertStatus(200);

        $this->assertStringContainsString('name="sort_order" class="form-control" value="7"', (string) $categoryForm->response()->getBody());
        $this->assertStringContainsString('name="sort_order" class="form-control" value="9"', (string) $menuItemForm->response()->getBody());
    }

    public function testAdminDashboardRendersQrCodeDownloadLink(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->get('admin');

        $result->assertStatus(200);
        $result->assertSee('Download QR code PNG');
        $result->assertSee('bestcafe/qr-code.png');
    }

    public function testPublicQrCodeEndpointDownloadsPngForCafePublicUrl(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $qrGenerator = new class extends \App\Services\QrCodeGenerator {
            public ?string $data = null;

            public function generatePng(string $data): ?string
            {
                $this->data = $data;

                return "\x89PNG\r\n\x1a\nfake-png";
            }
        };

        Services::injectMock('qrCodeGenerator', $qrGenerator);

        $result = $this->get('bestcafe/qr-code.png');

        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'image/png');
        $result->assertHeader('Content-Disposition', 'attachment; filename="cafemenu-bestcafe-qr.png"');

        $this->assertSame(site_url('bestcafe'), $qrGenerator->data);
    }

    public function testProtectedSuperAdminRouteRedirectsGuests(): void
    {
        $result = $this->get('superadmin');

        $result->assertRedirect();
        $result->assertRedirectTo('superadmin/login');
    }

    public function testSuperAdminLoginAcceptsSeededCredentials(): void
    {
        $result = $this->post('superadmin/login', [
            'username' => 'vosidiy',
            'password' => '123',
        ]);

        $result->assertRedirect();
        $result->assertRedirectTo('superadmin');
        $result->assertSessionHas('superadmin_id');
        $result->assertSessionHas('superadmin_username', 'vosidiy');
    }

    public function testSuperAdminLoginRejectsInvalidCredentials(): void
    {
        $result = $this->post('superadmin/login', [
            'username' => 'vosidiy',
            'password' => 'wrong',
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('error');
    }

    public function testSuperAdminCafeListRendersAllCafeDataAndLogoImage(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'bestcafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Best Cafe',
            'slogan'          => 'Fresh coffee every day',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'logo_path'       => 'uploads/bestcafe/logo.png',
            'currency_name'   => 'UZS',
            'theme_style'     => 'theme2',
            'address_text'    => 'Navoi street 12',
            'location_url'    => 'https://maps.google.com/?q=41.55,60.63',
            'extra_fee_enabled' => 1,
            'extra_fee_type'  => 'percent',
            'extra_fee_value' => 5,
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'active',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->get('superadmin');

        $result->assertStatus(200);
        $result->assertSee('Best Cafe');
        $result->assertSee('Fresh coffee every day');
        $result->assertDontSee('password_hash');
        $result->assertSee('uploads/bestcafe/logo.png');
        $result->assertSee('http://example.com/uploads/bestcafe/logo.png');
        $result->assertSee('superadmin/cafes/1/edit');
    }

    public function testLandingPagesRenderSuperAdminSettingsLinks(): void
    {
        $db = Database::connect('tests');
        $this->setLandingLinks($db, [
            'contact_url'           => 'https://contact.example.com/message',
            'social_page_link'      => 'https://social.example.com/cafemenu',
            'app_link_store_normal' => 'https://play.example.com/normal',
            'app_link_store_kiosk'  => 'https://play.example.com/kiosk',
            'app_link_local_normal' => 'https://downloads.example.com/normal.apk',
            'app_link_local_kiosk'  => 'https://downloads.example.com/kiosk.apk',
            'activation_url'        => 'https://pay.example.com/license',
        ]);

        $english = $this->get('/');

        $english->assertStatus(200);
        $english->assertSee('https://pay.example.com/license');
        $english->assertSee('https://contact.example.com/message');
        $english->assertSee('https://social.example.com/cafemenu');
        $english->assertSee('https://play.example.com/normal');
        $english->assertSee('https://play.example.com/kiosk');
        $english->assertSee('https://downloads.example.com/normal.apk');
        $english->assertSee('https://downloads.example.com/kiosk.apk');
        $english->assertDontSee('{{ Contact URL or messenger link }}');

        $russian = $this->get('ru');

        $russian->assertStatus(200);
        $russian->assertSee('https://pay.example.com/license');
        $russian->assertSee('https://contact.example.com/message');
        $russian->assertSee('https://social.example.com/cafemenu');
        $russian->assertSee('https://play.example.com/normal');
        $russian->assertSee('https://play.example.com/kiosk');
        $russian->assertSee('https://downloads.example.com/normal.apk');
        $russian->assertSee('https://downloads.example.com/kiosk.apk');
        $russian->assertDontSee('{{ Contact URL or messenger link }}');
    }

    public function testThankYouPageRendersSuperAdminContactUrl(): void
    {
        $db = Database::connect('tests');
        $this->setLandingLinks($db, [
            'contact_url' => 'https://contact.example.com/thanks',
        ]);

        $result = $this->get('thankyou');

        $result->assertStatus(200);
        $result->assertSee('https://contact.example.com/thanks');
        $result->assertDontSee('{{ Contact URL or messenger link }}');
    }

    public function testLandingPagesUseHashFallbackWhenAdminSettingsAreMissing(): void
    {
        $db = Database::connect('tests');
        $db->table('admin')->emptyTable();

        $english = $this->get('/');
        $russian = $this->get('ru');
        $thankYou = $this->get('thankyou');

        $english->assertStatus(200);
        $english->assertSee('href="#"');
        $russian->assertStatus(200);
        $russian->assertSee('href="#"');
        $thankYou->assertStatus(200);
        $thankYou->assertSee('href="#"');
    }

    public function testSuperAdminCanUpdateCafeBasicDataAndTouchMenuTimestamp(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'bestcafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Best Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'currency_name'   => 'UZS',
            'theme_style'     => 'theme1',
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'demo',
        ]);

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/cafes/1', [
            'code'          => '654321',
            'username'      => ' New Cafe ',
            'phone'         => '+998907770011',
            'person_name'   => 'Vali',
            'cafe_name'     => 'New Cafe Name',
            'slogan'        => 'Updated slogan',
            'currency_name' => 'USD',
            'status'        => 'inactive',
        ]);

        $result->assertRedirectTo('superadmin/cafes/1/edit');

        $row = $db->table('cafes')->where('id', 1)->get()->getRowArray();

        $this->assertSame('654321', $row['code']);
        $this->assertSame('newcafe', $row['username']);
        $this->assertSame('+998907770011', $row['phone']);
        $this->assertSame('Vali', $row['person_name']);
        $this->assertSame('New Cafe Name', $row['cafe_name']);
        $this->assertSame('Updated slogan', $row['slogan']);
        $this->assertSame('USD', $row['currency_name']);
        $this->assertSame('inactive', $row['status']);
        $this->assertNotSame('2026-04-02 14:30:00', $row['menu_updated_at']);
    }

    public function testSuperAdminCafeBasicUpdateRejectsDuplicateCode(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insertBatch([
            [
                'id'            => 1,
                'code'          => '123456',
                'username'      => 'bestcafe',
                'phone'         => '+998901234567',
                'person_name'   => 'Ali',
                'cafe_name'     => 'Best Cafe',
                'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
                'status'        => 'demo',
            ],
            [
                'id'            => 2,
                'code'          => '654321',
                'username'      => 'othercafe',
                'phone'         => '+998907770011',
                'person_name'   => 'Vali',
                'cafe_name'     => 'Other Cafe',
                'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
                'status'        => 'active',
            ],
        ]);

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/cafes/1', [
            'code'          => '654321',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'slogan'        => '',
            'currency_name' => 'UZS',
            'status'        => 'demo',
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('errors');

        $row = $db->table('cafes')->where('id', 1)->get()->getRowArray();

        $this->assertSame('123456', $row['code']);
    }

    public function testSuperAdminCanUpdateCafePasswordWithoutChangingBasicData(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '123456',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/cafes/1/password', [
            'new_password'     => 'secret456',
            'password_confirm' => 'secret456',
        ]);

        $result->assertRedirectTo('superadmin/cafes/1/edit');

        $row = $db->table('cafes')->where('id', 1)->get()->getRowArray();

        $this->assertSame('bestcafe', $row['username']);
        $this->assertSame('Best Cafe', $row['cafe_name']);
        $this->assertTrue(password_verify('secret456', $row['password_hash']));
    }

    public function testSuperAdminSettingsUpdateChangesActivationUrlUsedByPublicJson(): void
    {
        $db = Database::connect('tests');

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/settings', [
            'contact_url'           => 'https://t.me/cafemenu_support',
            'social_page_link'      => 'https://instagram.com/cafemenu',
            'app_link_store_normal' => 'https://play.google.com/store/apps/details?id=normal',
            'app_link_store_kiosk'  => 'https://play.google.com/store/apps/details?id=kiosk',
            'app_link_local_normal' => 'filemanager://normal.apk',
            'app_link_local_kiosk'  => 'filemanager://kiosk.apk',
            'activation_url'        => 'https://pay.example.com/from-superadmin',
        ]);

        $result->assertRedirectTo('superadmin/settings');

        $admin = $db->table('admin')->where('id', 1)->get()->getRowArray();

        $this->assertSame('https://pay.example.com/from-superadmin', $admin['activation_url']);

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'sleepycafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Sleepy Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'inactive',
        ]);

        $jsonResult = $this->get('sleepycafe/menu.json');
        $payload = json_decode($jsonResult->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('https://pay.example.com/from-superadmin', $payload['cafe']['activation_url']);
    }

    public function testSuperAdminAccountUpdateRequiresCurrentPasswordAndUpdatesSessionUsername(): void
    {
        $db = Database::connect('tests');

        $failed = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/account', [
            'username'         => 'boss',
            'current_password' => 'wrong',
            'new_password'     => '456',
            'password_confirm' => '456',
        ]);

        $failed->assertRedirect();
        $failed->assertSessionHas('error');

        $result = $this->withSession([
            'superadmin_id'       => 1,
            'superadmin_username' => 'vosidiy',
        ])->post('superadmin/account', [
            'username'         => 'boss',
            'current_password' => '123',
            'new_password'     => '456',
            'password_confirm' => '456',
        ]);

        $result->assertRedirectTo('superadmin/account');
        $result->assertSessionHas('superadmin_username', 'boss');

        $admin = $db->table('admin')->where('id', 1)->get()->getRowArray();

        $this->assertSame('boss', $admin['username']);
        $this->assertTrue(password_verify('456', $admin['password_hash']));
    }

    public function testRegistrationCreatesCafeAndEnglishDefaultLanguageAndRedirectsToDashboard(): void
    {
        $result = $this->post('register', [
            'username'         => 'bestcafe',
            'phone'            => '+998901234567',
            'person_name'      => 'Ali',
            'cafe_name'        => 'Best Cafe',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirect();
        $result->assertRedirectTo('admin');

        $row = Database::connect('tests')->table('cafes')->where('username', 'bestcafe')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) ($row['code'] ?? ''));
        $this->assertTrue(password_verify('secret123', $row['password_hash']));
        $this->assertSame('USD', $row['currency_name']);
        $this->assertSame('demo', $row['status']);

        $languageRow = Database::connect('tests')->table('cafe_languages')->where('cafe_id', $row['id'])->get()->getRowArray();

        $this->assertNotNull($languageRow);
        $this->assertSame('en', $languageRow['language_code']);
        $this->assertSame(1, (int) $languageRow['sort_order']);
    }

    public function testRegistrationNormalizesUppercaseAndSpacesInUsername(): void
    {
        $result = $this->post('register', [
            'username'         => ' Best Cafe ',
            'phone'            => '+998901234567',
            'person_name'      => 'Ali',
            'cafe_name'        => 'Best Cafe',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirectTo('admin');

        $row = Database::connect('tests')->table('cafes')->where('username', 'bestcafe')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertSame('demo', $row['status']);
    }

    public function testRegistrationStoresProvidedCurrency(): void
    {
        $result = $this->post('register', [
            'username'         => 'bestcafe',
            'phone'            => '+998901234567',
            'person_name'      => 'Ali',
            'cafe_name'        => 'Best Cafe',
            'currency_name'    => 'UZS',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirectTo('admin');

        $row = Database::connect('tests')->table('cafes')->where('username', 'bestcafe')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertSame('UZS', $row['currency_name']);
    }

    public function testRegistrationRejectsCurrencyLongerThanSixCharacters(): void
    {
        $result = $this->post('register', [
            'username'         => 'bestcafe',
            'phone'            => '+998901234567',
            'person_name'      => 'Ali',
            'cafe_name'        => 'Best Cafe',
            'currency_name'    => 'TOOLONG',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('errors');

        $cafes = Database::connect('tests')->table('cafes')->where('username', 'bestcafe')->countAllResults();

        $this->assertSame(0, $cafes);
    }

    public function testRegistrationCanSucceedWithoutCodeWhenGenerationCollidesRepeatedly(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '123456',
            'username'      => 'existingcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Existing Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $controller = new class extends \App\Controllers\AuthController {
            protected function generateCafeCode(): string
            {
                return '123456';
            }
        };

        $controller->initController(
            Services::request(),
            Services::response(),
            Services::logger(),
        );

        $_POST = [
            'username'         => 'bestcafe',
            'phone'            => '+998998887766',
            'person_name'      => 'Vali',
            'cafe_name'        => 'Other Cafe',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ];

        $response = $controller->store();

        $this->assertTrue($response->isRedirect());

        $row = $db->table('cafes')->where('username', 'bestcafe')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNull($row['code']);
        $this->assertSame('demo', $row['status']);
    }

    public function testMenuJsonReturnsMultilingualPayloadAndPublicFilters(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'bestcafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Best Cafe',
            'slogan'          => 'Fresh coffee every day',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'currency_name'   => 'UZS',
            'theme_style'     => 'theme2',
            'address_text'    => 'Navoi street 12',
            'location_url'    => 'https://maps.google.com/?q=41.55,60.63',
            'extra_fee_enabled' => 1,
            'extra_fee_type'  => 'percent',
            'extra_fee_value' => 5,
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'active',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $db->table('cafe_languages')->insertBatch([
            [
                'id'            => 1,
                'cafe_id'       => 1,
                'language_code' => 'ru',
                'sort_order'    => 1,
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 2,
                'cafe_id'       => 1,
                'language_code' => 'en',
                'sort_order'    => 2,
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
        ]);

        $db->table('cafe_fee_translations')->insertBatch([
            [
                'id'            => 1,
                'cafe_id'       => 1,
                'language_code' => 'ru',
                'label'         => 'Сервисный сбор',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 2,
                'cafe_id'       => 1,
                'language_code' => 'en',
                'label'         => 'Service fee',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
        ]);

        $db->table('categories')->insertBatch([
            [
                'id'         => 1,
                'cafe_id'    => 1,
                'sort_order' => 1,
                'is_active'  => 1,
                'icon_path'  => 'uploads/bestcafe/drinks-icon.png',
                'created_at' => '2026-04-02 14:30:00',
                'updated_at' => '2026-04-02 14:30:00',
            ],
            [
                'id'         => 2,
                'cafe_id'    => 1,
                'sort_order' => 2,
                'is_active'  => 0,
                'created_at' => '2026-04-02 14:30:00',
                'updated_at' => '2026-04-02 14:30:00',
            ],
        ]);

        $db->table('category_translations')->insertBatch([
            [
                'id'            => 1,
                'category_id'   => 1,
                'language_code' => 'ru',
                'name'          => 'Напитки',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 2,
                'category_id'   => 1,
                'language_code' => 'en',
                'name'          => 'Drinks',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 3,
                'category_id'   => 2,
                'language_code' => 'ru',
                'name'          => 'Скрытое',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
        ]);

        $db->table('menu_items')->insertBatch([
            [
                'id'           => 11,
                'cafe_id'      => 1,
                'category_id'  => 1,
                'price'        => 18000,
                'image_path'   => 'uploads/bestcafe/cappuccino.jpg',
                'is_available' => 1,
                'sort_order'   => 1,
                'created_at'   => '2026-04-02 14:30:00',
                'updated_at'   => '2026-04-02 14:30:00',
            ],
            [
                'id'           => 12,
                'cafe_id'      => 1,
                'category_id'  => 2,
                'price'        => 35000,
                'image_path'   => null,
                'is_available' => 1,
                'sort_order'   => 2,
                'created_at'   => '2026-04-02 14:30:00',
                'updated_at'   => '2026-04-02 14:30:00',
            ],
            [
                'id'           => 13,
                'cafe_id'      => 1,
                'category_id'  => 1,
                'price'        => 16000,
                'image_path'   => null,
                'is_available' => 0,
                'sort_order'   => 3,
                'created_at'   => '2026-04-02 14:30:00',
                'updated_at'   => '2026-04-02 14:30:00',
            ],
        ]);

        $db->table('menu_item_translations')->insertBatch([
            [
                'id'            => 1,
                'menu_item_id'  => 11,
                'language_code' => 'ru',
                'name'          => 'Капучино',
                'description'   => 'Горячий кофе',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 2,
                'menu_item_id'  => 11,
                'language_code' => 'en',
                'name'          => 'Cappuccino',
                'description'   => 'Hot coffee',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 3,
                'menu_item_id'  => 12,
                'language_code' => 'ru',
                'name'          => 'Скрытый бургер',
                'description'   => 'Не должно отображаться',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
            [
                'id'            => 4,
                'menu_item_id'  => 13,
                'language_code' => 'ru',
                'name'          => 'Недоступный кофе',
                'description'   => 'Не должно отображаться',
                'created_at'    => '2026-04-02 14:30:00',
                'updated_at'    => '2026-04-02 14:30:00',
            ],
        ]);

        $result = $this->get('bestcafe/menu.json');

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('bestcafe', $payload['meta']['username']);
        $this->assertArrayNotHasKey('version', $payload['meta']);
        $this->assertSame('ru', $payload['meta']['default_language']);
        $this->assertCount(2, $payload['meta']['languages']);
        $this->assertSame('ru-RU', $payload['meta']['languages'][0]['locale']);
        $this->assertSame('en-GB', $payload['meta']['languages'][1]['locale']);
        $this->assertSame('Fresh coffee every day', $payload['cafe']['slogan']);
        $this->assertTrue($payload['cafe']['extra_fee']['enabled']);
        $this->assertSame('percent', $payload['cafe']['extra_fee']['type']);
        $this->assertSame(5.0, $payload['cafe']['extra_fee']['value']);
        $this->assertSame('Сервисный сбор', $payload['cafe']['extra_fee']['translations']['ru']['label']);
        $this->assertSame('Service fee', $payload['cafe']['extra_fee']['translations']['en']['label']);
        $this->assertCount(1, $payload['categories']);
        $this->assertArrayNotHasKey('name', $payload['categories'][0]);
        $this->assertSame('http://example.com/uploads/bestcafe/drinks-icon.png', $payload['categories'][0]['icon_url']);
        $this->assertSame('Напитки', $payload['categories'][0]['translations']['ru']['name']);
        $this->assertSame('Drinks', $payload['categories'][0]['translations']['en']['name']);
        $this->assertCount(1, $payload['items']);
        $this->assertArrayNotHasKey('name', $payload['items'][0]);
        $this->assertArrayNotHasKey('description', $payload['items'][0]);
        $this->assertSame('Капучино', $payload['items'][0]['translations']['ru']['name']);
        $this->assertSame('Cappuccino', $payload['items'][0]['translations']['en']['name']);
        $this->assertSame('http://example.com/uploads/bestcafe/cappuccino.jpg', $payload['items'][0]['image_url']);
        $this->assertSame(['ru', 'en'], array_keys($payload['ui_translations']));
        $this->assertSame('Выбрано', $payload['ui_translations']['ru']['selected_button']);
        $this->assertSame('Selected', $payload['ui_translations']['en']['selected_button']);
        $this->assertSame('Выбрано позиций: {count}', $payload['ui_translations']['ru']['cart_bar_selected_count']);
        $this->assertArrayNotHasKey('tr', $payload['ui_translations']);
        $this->assertArrayNotHasKey('pwa_icon_url', $payload['cafe']);
    }

    public function testMenuJsonFallsBackToConfiguredEnglishDefaultWhenCafeHasNoLanguageRows(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'bestcafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Best Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'active',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $result = $this->get('bestcafe/menu.json');

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('en', $payload['meta']['default_language']);
        $this->assertSame('en', $payload['meta']['languages'][0]['code']);
        $this->assertSame('en-GB', $payload['meta']['languages'][0]['locale']);
        $this->assertFalse($payload['cafe']['extra_fee']['enabled']);
        $this->assertNull($payload['cafe']['extra_fee']['type']);
        $this->assertNull($payload['cafe']['extra_fee']['value']);
        $this->assertSame([], $payload['cafe']['extra_fee']['translations']);
        $this->assertSame(['en'], array_keys($payload['ui_translations']));
        $this->assertSame('Menu language', $payload['ui_translations']['en']['menu_language_label']);
    }

    public function testDemoCafeMenuShellShowsActivationNotice(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'democafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Demo Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'demo',
        ]);

        $result = $this->get('democafe');

        $result->assertStatus(200);
        $result->assertSee('Demo cafe.');
        $result->assertSee('Activate now');
        $result->assertSee('https://pay.example.com/activate');
        $result->assertSee('/menu-favicon/apple-touch-icon.png');
        $result->assertSee('/menu-favicon/favicon-32x32.png');
        $result->assertSee('/menu-favicon/favicon-16x16.png');
        $result->assertSee('/menu-favicon/site.webmanifest');
        $result->assertDontSee('/democafe/manifest.webmanifest');
        $result->assertDontSee('Install app');
        $result->assertDontSee('/sw.js');
    }

    public function testInactiveCafeSlugShowsActivationPage(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'sleepycafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Sleepy Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'inactive',
        ]);

        $result = $this->get('sleepycafe');

        $result->assertStatus(200);
        $result->assertSee('Cafe is deactivated');
        $result->assertSee('Activate cafe');
        $result->assertSee('https://pay.example.com/activate');
    }

    public function testInactiveCafeMenuJsonReturnsInactiveEnvelope(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'sleepycafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Sleepy Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'inactive',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $result = $this->get('sleepycafe/menu.json');

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('public_status', $payload);
        $this->assertSame('inactive', $payload['cafe']['status']);
        $this->assertSame('https://pay.example.com/activate', $payload['cafe']['activation_url']);
        $this->assertSame([], $payload['categories']);
        $this->assertSame([], $payload['items']);
        $this->assertFalse($payload['cafe']['extra_fee']['enabled']);
    }

    public function testDemoCafeSeesAdminActivationBannerOnDashboard(): void
    {
        $db = Database::connect('tests');
        $this->setLandingLinks($db, [
            'activation_url' => 'https://pay.example.com/activate',
            'contact_url'    => 'https://support.example.com/contact',
        ]);

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'democafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Demo Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'demo',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'democafe',
        ])->get('admin');

        $result->assertStatus(200);
        $result->assertSee('Cafe is in demo mode. 7 Days free trial.');
        $result->assertSee('https://pay.example.com/activate');
        $result->assertSee('https://support.example.com/contact');
        $result->assertDontSee('{{ Contact URL or messenger link }}');
    }

    public function testInactiveCafeSeesAdminActivationBannerOnCategoriesPage(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'sleepycafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Sleepy Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'inactive',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'sleepycafe',
        ])->get('admin/categories');

        $result->assertStatus(200);
        $result->assertSee('Cafe is deactivated. Activate it to restore access.');
        $result->assertSee('https://pay.example.com/activate');
    }

    public function testActiveCafeDoesNotSeeAdminActivationBanner(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'activecafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Active Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'activecafe',
        ])->get('admin');

        $result->assertStatus(200);
        $result->assertDontSee('Activate it to go live.');
        $result->assertDontSee('Activate it to restore public access.');
    }

    public function testRegistrationWithDuplicateUsernameFailsWithoutCreatingSecondCafe(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '123456',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->post('register', [
            'username'         => 'bestcafe',
            'phone'            => '+998998887766',
            'person_name'      => 'Vali',
            'cafe_name'        => 'Other Cafe',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirect();

        $cafes = $db->table('cafes')->where('username', 'bestcafe')->get()->getResultArray();

        $this->assertCount(1, $cafes);
    }

    public function testRegistrationTreatsFormattedUsernameVariantsAsDuplicates(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '123456',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->post('register', [
            'username'         => ' BEST CAFE ',
            'phone'            => '+998998887766',
            'person_name'      => 'Vali',
            'cafe_name'        => 'Other Cafe',
            'password'         => 'secret123',
            'password_confirm' => 'secret123',
        ]);

        $result->assertRedirect();

        $cafes = $db->table('cafes')->where('username', 'bestcafe')->get()->getResultArray();

        $this->assertCount(1, $cafes);
    }

    public function testLoginAcceptsUppercaseAndSpacesInUsername(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '123456',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->post('login', [
            'username' => ' Best Cafe ',
            'password' => 'secret123',
        ]);

        $result->assertRedirectTo('admin');
    }

    public function testDemoCafeCanLogin(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'democafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Demo Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'demo',
        ]);

        $result = $this->post('login', [
            'username' => 'democafe',
            'password' => 'secret123',
        ]);

        $result->assertRedirectTo('admin');
    }

    public function testInactiveCafeCannotLogin(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'sleepycafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Sleepy Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'inactive',
        ]);

        $result = $this->post('login', [
            'username' => 'sleepycafe',
            'password' => 'secret123',
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('error');
    }

    public function testMenuJsonCanBeFetchedByPairingCode(): void
    {
        $db = Database::connect('tests');
        $this->setActivationUrl($db, 'https://pay.example.com/activate');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'bestcafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Best Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'currency_name'   => 'UZS',
            'theme_style'     => 'theme2',
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'active',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $db->table('cafe_languages')->insert([
            'id'            => 1,
            'cafe_id'       => 1,
            'language_code' => 'ru',
            'sort_order'    => 1,
            'created_at'    => '2026-04-02 14:30:00',
            'updated_at'    => '2026-04-02 14:30:00',
        ]);

        $result = $this->get('code/123456');

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('bestcafe', $payload['meta']['username']);
        $this->assertSame('Best Cafe', $payload['cafe']['name']);
        $this->assertSame('https://pay.example.com/activate', $payload['cafe']['activation_url']);
    }

    public function testInactiveCafeMenuJsonCanBeFetchedByPairingCodeAsInactiveEnvelope(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'              => 1,
            'code'            => '123456',
            'username'        => 'sleepycafe',
            'phone'           => '+998901234567',
            'person_name'     => 'Ali',
            'cafe_name'       => 'Sleepy Cafe',
            'password_hash'   => password_hash('secret123', PASSWORD_DEFAULT),
            'menu_updated_at' => '2026-04-02 14:30:00',
            'status'          => 'inactive',
            'created_at'      => '2026-04-02 14:30:00',
            'updated_at'      => '2026-04-02 14:30:00',
        ]);

        $result = $this->get('code/123456');

        $result->assertStatus(200);
        $payload = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('public_status', $payload);
        $this->assertSame('inactive', $payload['cafe']['status']);
        $this->assertSame([], $payload['items']);
    }

    public function testSettingsUpdatePreservesStoredCafeStatus(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'democafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Demo Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'currency_name' => 'UZS',
            'theme_style'   => 'theme1',
            'status'        => 'demo',
        ]);

        $db->table('cafe_languages')->insert([
            'cafe_id'       => 1,
            'language_code' => 'en',
            'sort_order'    => 1,
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'democafe',
        ])->post('admin/settings', [
            'phone'         => '+998907770011',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Demo Cafe Updated',
            'slogan'        => 'New slogan',
            'currency_name' => 'UZS',
            'theme_style'   => 'theme1',
            'address_text'  => '',
            'location_url'  => '',
            'languages'     => ['en'],
        ]);

        $result->assertRedirectTo('admin/settings');

        $row = $db->table('cafes')->where('id', 1)->get()->getRowArray();

        $this->assertSame('demo', $row['status']);
        $this->assertSame('Demo Cafe Updated', $row['cafe_name']);
    }

    public function testSettingsPageRendersSeparateSettingsExtraFeeAndPasswordForms(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->get('admin/settings');

        $result->assertStatus(200);

        $body = (string) $result->getBody();

        $this->assertStringContainsString('admin/settings', $body);
        $this->assertStringContainsString('admin/settings/extra-fee', $body);
        $this->assertStringContainsString('admin/settings/password', $body);
        $this->assertStringContainsString('id="extraFeeDetails"', $body);
    }

    public function testMainSettingsUpdateDoesNotChangeExtraFeeFieldsOrTranslations(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'                => 1,
            'username'          => 'bestcafe',
            'phone'             => '+998901234567',
            'person_name'       => 'Ali',
            'cafe_name'         => 'Best Cafe',
            'password_hash'     => password_hash('secret123', PASSWORD_DEFAULT),
            'currency_name'     => 'USD',
            'theme_style'       => 'theme1',
            'extra_fee_enabled' => 1,
            'extra_fee_type'    => 'percent',
            'extra_fee_value'   => '5.00',
            'status'            => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);
        $db->table('cafe_fee_translations')->insert(['cafe_id' => 1, 'language_code' => 'en', 'label' => 'Service fee']);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings', [
            'person_name'       => 'Ali Updated',
            'phone'             => '+998907770011',
            'cafe_name'         => 'Best Cafe Updated',
            'slogan'            => '',
            'currency_name'     => 'UZS',
            'theme_style'       => 'theme2',
            'address_text'      => '',
            'location_url'      => '',
            'languages'         => ['en', '', ''],
            'extra_fee_enabled' => '0',
            'extra_fee_type'    => 'fixed',
            'extra_fee_value'   => '100.00',
            'fee_translations'  => [
                'en' => ['label' => 'Changed fee'],
            ],
        ]);

        $result->assertRedirectTo('admin/settings');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();
        $translation = $db->table('cafe_fee_translations')->where('cafe_id', 1)->where('language_code', 'en')->get()->getRowArray();

        $this->assertSame('Ali Updated', $cafe['person_name']);
        $this->assertSame(1, (int) $cafe['extra_fee_enabled']);
        $this->assertSame('percent', $cafe['extra_fee_type']);
        $this->assertSame('5.00', (string) $cafe['extra_fee_value']);
        $this->assertSame('Service fee', $translation['label']);
    }

    public function testMenuJsonByInvalidPairingCodeReturnsNotFound(): void
    {
        $result = $this->get('code/999999');

        $result->assertStatus(404);
    }

    public function testCategoryCreatePersistsTranslationsForEnabledCafeLanguages(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '234567',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 2],
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/categories', [
            'sort_order'          => 1,
            'is_active'           => 1,
            'translations'        => [
                'ru' => ['name' => 'Напитки'],
                'en' => ['name' => 'Drinks'],
            ],
        ]);

        $result->assertRedirectTo('admin/categories');

        $category = $db->table('categories')->where('cafe_id', 1)->get()->getRowArray();

        $this->assertNotNull($category);
        $this->assertNull($category['icon_path']);

        $translations = $db->table('category_translations')->where('category_id', $category['id'])->orderBy('language_code', 'ASC')->get()->getResultArray();

        $this->assertCount(2, $translations);
        $this->assertSame('Drinks', $translations[0]['name']);
        $this->assertSame('Напитки', $translations[1]['name']);
    }

    public function testCategoryCreateCanPersistMockedIconPath(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '234567',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1]);

        $_SESSION['cafe_id'] = 1;
        $_SESSION['username'] = 'bestcafe';

        $response = $this->postCategoryThroughController([
            'sort_order'   => 1,
            'is_active'    => 1,
            'translations' => [
                'ru' => ['name' => 'Напитки'],
            ],
        ], null, 'uploads/bestcafe/drinks.png');

        $this->assertTrue($response->isRedirect());

        $category = $db->table('categories')->where('cafe_id', 1)->get()->getRowArray();

        $this->assertNotNull($category);
        $this->assertSame('uploads/bestcafe/drinks.png', $category['icon_path']);
    }

    public function testCategoryUpdatePreservesExistingIconWhenNoNewUploadProvided(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '234567',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1]);
        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 1,
            'is_active'  => 1,
            'icon_path'  => 'uploads/bestcafe/original.png',
        ]);
        $db->table('category_translations')->insert([
            'category_id'   => 1,
            'language_code' => 'ru',
            'name'          => 'Напитки',
        ]);

        $_SESSION['cafe_id'] = 1;
        $_SESSION['username'] = 'bestcafe';

        $response = $this->postCategoryThroughController([
            'sort_order'   => 2,
            'is_active'    => 1,
            'translations' => [
                'ru' => ['name' => 'Напитки'],
            ],
        ], 1, null);

        $this->assertTrue($response->isRedirect());

        $category = $db->table('categories')->where('id', 1)->get()->getRowArray();

        $this->assertSame('uploads/bestcafe/original.png', $category['icon_path']);
        $this->assertSame(2, (int) $category['sort_order']);
    }

    public function testCategoryUpdateCanRemoveExistingIcon(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '234567',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1]);
        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 1,
            'is_active'  => 1,
            'icon_path'  => 'uploads/bestcafe/original.png',
        ]);
        $db->table('category_translations')->insert([
            'category_id'   => 1,
            'language_code' => 'ru',
            'name'          => 'Напитки',
        ]);

        $_SESSION['cafe_id'] = 1;
        $_SESSION['username'] = 'bestcafe';

        $response = $this->postCategoryThroughController([
            'sort_order'   => 2,
            'is_active'    => 1,
            'remove_icon'  => 1,
            'translations' => [
                'ru' => ['name' => 'Напитки'],
            ],
        ], 1, null);

        $this->assertTrue($response->isRedirect());

        $category = $db->table('categories')->where('id', 1)->get()->getRowArray();

        $this->assertNull($category['icon_path']);
    }

    public function testAdminCategoriesIndexShowsEnabledTranslationsOnly(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '345679',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 2],
        ]);

        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 1,
            'is_active'  => 1,
        ]);

        $db->table('category_translations')->insertBatch([
            ['category_id' => 1, 'language_code' => 'en', 'name' => 'Drinks'],
            ['category_id' => 1, 'language_code' => 'ru', 'name' => 'напитки'],
            ['category_id' => 1, 'language_code' => 'de', 'name' => 'Getranke'],
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->get('admin/categories');

        $result->assertStatus(200);

        $body = (string) $result->getBody();

        $this->assertStringContainsString('🇺🇸 Drinks', $body);
        $this->assertStringContainsString('🇷🇺 напитки', $body);
        $this->assertStringNotContainsString('Getranke', $body);
        $this->assertLessThan(
            strpos($body, '🇷🇺 напитки'),
            strpos($body, '🇺🇸 Drinks'),
        );
    }

    public function testCafeSettingsRejectDuplicateLanguages(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '345678',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings', [
            'person_name'   => 'Ali',
            'phone'         => '+998901234567',
            'cafe_name'     => 'Best Cafe',
            'slogan'        => '',
            'currency_name' => 'UZS',
            'theme_style'   => 'theme1',
            'address_text'  => '',
            'location_url'  => '',
            'languages'     => ['en', 'en', ''],
        ]);

        $result->assertRedirect();

        $languages = $db->table('cafe_languages')->where('cafe_id', 1)->orderBy('sort_order', 'ASC')->get()->getResultArray();

        $this->assertCount(1, $languages);
        $this->assertSame('en', $languages[0]['language_code']);
    }

    public function testCafeSettingsCanPersistFixedExtraFeeAndExposeItInMenuJson(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '445566',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings/extra-fee', [
            'extra_fee_enabled' => '1',
            'extra_fee_type'    => 'fixed',
            'extra_fee_value'   => '10.00',
            'fee_translations'  => [
                'en' => ['label' => 'Delivery fee'],
            ],
        ]);

        $result->assertRedirectTo('admin/settings');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();
        $translation = $db->table('cafe_fee_translations')->where('cafe_id', 1)->where('language_code', 'en')->get()->getRowArray();

        $this->assertSame(1, (int) $cafe['extra_fee_enabled']);
        $this->assertSame('fixed', $cafe['extra_fee_type']);
        $this->assertSame('10.00', (string) $cafe['extra_fee_value']);
        $this->assertNotNull($translation);
        $this->assertSame('Delivery fee', $translation['label']);

        $payload = json_decode($this->get('bestcafe/menu.json')->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($payload['cafe']['extra_fee']['enabled']);
        $this->assertSame('fixed', $payload['cafe']['extra_fee']['type']);
        $this->assertSame(10.0, $payload['cafe']['extra_fee']['value']);
        $this->assertSame('Delivery fee', $payload['cafe']['extra_fee']['translations']['en']['label']);
    }

    public function testCafeSettingsCanPersistPercentExtraFeeAndExposeItInMenuJson(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '556677',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 2],
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings/extra-fee', [
            'extra_fee_enabled' => '1',
            'extra_fee_type'    => 'percent',
            'extra_fee_value'   => '5.00',
            'fee_translations'  => [
                'ru' => ['label' => 'Сервисный сбор'],
                'en' => ['label' => 'Service fee'],
            ],
        ]);

        $result->assertRedirectTo('admin/settings');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();
        $translations = $db->table('cafe_fee_translations')->where('cafe_id', 1)->orderBy('language_code', 'ASC')->get()->getResultArray();

        $this->assertSame(1, (int) $cafe['extra_fee_enabled']);
        $this->assertSame('percent', $cafe['extra_fee_type']);
        $this->assertSame('5.00', (string) $cafe['extra_fee_value']);
        $this->assertCount(2, $translations);

        $payload = json_decode($this->get('bestcafe/menu.json')->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($payload['cafe']['extra_fee']['enabled']);
        $this->assertSame('percent', $payload['cafe']['extra_fee']['type']);
        $this->assertSame(5.0, $payload['cafe']['extra_fee']['value']);
        $this->assertSame('Сервисный сбор', $payload['cafe']['extra_fee']['translations']['ru']['label']);
        $this->assertSame('Service fee', $payload['cafe']['extra_fee']['translations']['en']['label']);
    }

    public function testExtraFeeSettingsCanDisableFeeWithoutClearingStoredDetails(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'                => 1,
            'code'              => '556676',
            'username'          => 'bestcafe',
            'phone'             => '+998901234567',
            'person_name'       => 'Ali',
            'cafe_name'         => 'Best Cafe',
            'password_hash'     => password_hash('secret123', PASSWORD_DEFAULT),
            'extra_fee_enabled' => 1,
            'extra_fee_type'    => 'fixed',
            'extra_fee_value'   => '10.00',
            'status'            => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);
        $db->table('cafe_fee_translations')->insert(['cafe_id' => 1, 'language_code' => 'en', 'label' => 'Delivery fee']);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings/extra-fee', [
            'extra_fee_type'   => 'percent',
            'extra_fee_value'  => '99.00',
            'fee_translations' => [
                'en' => ['label' => 'Changed fee'],
            ],
        ]);

        $result->assertRedirectTo('admin/settings');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();
        $translation = $db->table('cafe_fee_translations')->where('cafe_id', 1)->where('language_code', 'en')->get()->getRowArray();

        $this->assertSame(0, (int) $cafe['extra_fee_enabled']);
        $this->assertSame('fixed', $cafe['extra_fee_type']);
        $this->assertSame('10.00', (string) $cafe['extra_fee_value']);
        $this->assertSame('Delivery fee', $translation['label']);

        $payload = json_decode($this->get('bestcafe/menu.json')->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertFalse($payload['cafe']['extra_fee']['enabled']);
        $this->assertNull($payload['cafe']['extra_fee']['type']);
        $this->assertNull($payload['cafe']['extra_fee']['value']);
        $this->assertSame([], $payload['cafe']['extra_fee']['translations']);
    }

    public function testExtraFeeSettingsRejectEnabledFeeWithoutValidTypeAndValue(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'                => 1,
            'username'          => 'bestcafe',
            'phone'             => '+998901234567',
            'person_name'       => 'Ali',
            'cafe_name'         => 'Best Cafe',
            'password_hash'     => password_hash('secret123', PASSWORD_DEFAULT),
            'extra_fee_enabled' => 0,
            'status'            => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings/extra-fee', [
            'extra_fee_enabled' => '1',
            'extra_fee_type'    => '',
            'extra_fee_value'   => '0',
            'fee_translations'  => [
                'en' => ['label' => 'Delivery fee'],
            ],
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('errors');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();

        $this->assertSame(0, (int) $cafe['extra_fee_enabled']);
        $this->assertNull($cafe['extra_fee_type']);
        $this->assertNull($cafe['extra_fee_value']);
    }

    public function testExtraFeeSettingsRejectEnabledFeeWithoutDefaultLanguageLabel(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'                => 1,
            'username'          => 'bestcafe',
            'phone'             => '+998901234567',
            'person_name'       => 'Ali',
            'cafe_name'         => 'Best Cafe',
            'password_hash'     => password_hash('secret123', PASSWORD_DEFAULT),
            'extra_fee_enabled' => 0,
            'status'            => 'active',
        ]);

        $db->table('cafe_languages')->insert(['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/settings/extra-fee', [
            'extra_fee_enabled' => '1',
            'extra_fee_type'    => 'fixed',
            'extra_fee_value'   => '10.00',
            'fee_translations'  => [
                'en' => ['label' => ''],
            ],
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('errors');

        $cafe = $db->table('cafes')->where('id', 1)->get()->getRowArray();
        $translations = $db->table('cafe_fee_translations')->where('cafe_id', 1)->get()->getResultArray();

        $this->assertSame(0, (int) $cafe['extra_fee_enabled']);
        $this->assertSame([], $translations);
    }

    public function testCategoryCreateShowsUploadTooLargeErrorWhenMultipartRequestExceedsPostMaxSize(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '556678',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->withHeaders($this->multipartTooLargeHeaders())
            ->post('admin/categories', []);

        $result->assertRedirect();
        $result->assertSessionHas('error', $this->uploadTooLargeMessage('post_max_size'));
    }

    public function testCafeSettingsShowsUploadTooLargeErrorWhenMultipartRequestExceedsPostMaxSize(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '556679',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->withHeaders($this->multipartTooLargeHeaders())
            ->post('admin/settings', []);

        $result->assertRedirect();
        $result->assertSessionHas('error', $this->uploadTooLargeMessage('post_max_size'));
    }

    public function testMenuItemCreateShowsUploadTooLargeErrorInsteadOfCategoryOwnershipMessageWhenMultipartRequestExceedsPostMaxSize(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '556680',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->withHeaders($this->multipartTooLargeHeaders())
            ->post('admin/menu-items', []);

        $result->assertRedirect();
        $result->assertSessionHas('error', $this->uploadTooLargeMessage('post_max_size'));
        $this->assertNotSame($this->selectedCategoryNotOwnedMessage(), $_SESSION['error'] ?? null);
        $this->assertNull($db->table('menu_items')->where('cafe_id', 1)->get()->getRowArray());
    }

    public function testMenuItemCreateRejectsSecondaryDescriptionWithoutName(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '456789',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 2],
        ]);

        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 1,
            'is_active'  => 1,
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->post('admin/menu-items', [
            'category_id'   => 1,
            'price'         => '18000',
            'is_available'  => 1,
            'sort_order'    => 1,
            'translations'  => [
                'ru' => ['name' => 'Капучино', 'description' => 'Горячий кофе'],
                'en' => ['name' => '', 'description' => 'Hot coffee'],
            ],
        ]);

        $result->assertRedirect();
        $this->assertNull($db->table('menu_items')->where('cafe_id', 1)->get()->getRowArray());
    }

    public function testAdminMenuItemsIndexShowsEnabledTranslationsAndSearchesAcrossThem(): void
    {
        $db = Database::connect('tests');

        $db->table('cafes')->insert([
            'id'            => 1,
            'code'          => '567890',
            'username'      => 'bestcafe',
            'phone'         => '+998901234567',
            'person_name'   => 'Ali',
            'cafe_name'     => 'Best Cafe',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'status'        => 'active',
        ]);

        $db->table('cafe_languages')->insertBatch([
            ['cafe_id' => 1, 'language_code' => 'en', 'sort_order' => 1],
            ['cafe_id' => 1, 'language_code' => 'ru', 'sort_order' => 2],
        ]);

        $db->table('categories')->insert([
            'id'         => 1,
            'cafe_id'    => 1,
            'sort_order' => 1,
            'is_active'  => 1,
        ]);

        $db->table('category_translations')->insertBatch([
            ['category_id' => 1, 'language_code' => 'en', 'name' => 'Drinks'],
            ['category_id' => 1, 'language_code' => 'ru', 'name' => 'Напитки'],
        ]);

        $db->table('menu_items')->insert([
            'id'           => 1,
            'cafe_id'      => 1,
            'category_id'  => 1,
            'price'        => 18000,
            'image_path'   => null,
            'is_available' => 1,
            'sort_order'   => 1,
        ]);

        $db->table('menu_item_translations')->insertBatch([
            ['menu_item_id' => 1, 'language_code' => 'en', 'name' => 'Coca cola drink', 'description' => 'Some text about coca cola'],
            ['menu_item_id' => 1, 'language_code' => 'ru', 'name' => 'напиток Кока-кола', 'description' => 'Текст о кока-коле'],
            ['menu_item_id' => 1, 'language_code' => 'de', 'name' => 'Cola Getrank', 'description' => 'Sollte versteckt bleiben'],
        ]);

        $result = $this->withSession([
            'cafe_id'  => 1,
            'username' => 'bestcafe',
        ])->get('admin/menu-items');

        $result->assertStatus(200);

        $body = (string) $result->getBody();

        $this->assertStringContainsString('🇺🇸 Coca cola drink', $body);
        $this->assertStringContainsString('Some text about coca cola', $body);
        $this->assertStringContainsString('🇷🇺 напиток Кока-кола', $body);
        $this->assertStringContainsString('Текст о кока-коле', $body);
        $this->assertStringNotContainsString('Cola Getrank', $body);
        $this->assertStringContainsString('data-name="coca cola drink some text about coca cola напиток кока-кола текст о кока-коле"', mb_strtolower($body, 'UTF-8'));
        $this->assertLessThan(
            strpos($body, '🇷🇺 напиток Кока-кола'),
            strpos($body, '🇺🇸 Coca cola drink'),
        );
    }

    private function postCategoryThroughController(array $post, ?int $categoryId = null, ?string $storedIconPath = null)
    {
        Services::resetSingle('incomingrequest');
        Services::resetSingle('response');

        $request = service('incomingrequest', config(\Config\App::class), false);
        $request->setMethod('post');
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        $controller = new class($storedIconPath) extends CategoryController {
            public function __construct(
                private readonly ?string $mockStoredIconPath,
            ) {
                parent::__construct();
            }

            protected function storeCategoryIcon(string $username): ?string
            {
                return $this->mockStoredIconPath;
            }
        };

        $controller->initController(
            $request,
            service('response', null, false),
            Services::logger(),
        );

        return $categoryId === null ? $controller->create() : $controller->update($categoryId);
    }

    /**
     * @return array<string, string>
     */
    private function multipartTooLargeHeaders(): array
    {
        return [
            'Content-Type'   => 'multipart/form-data; boundary=----cafemenu-boundary',
            'Content-Length' => (string) ($this->parseIniSizeToBytes((string) ini_get('post_max_size')) + 1),
        ];
    }

    private function uploadTooLargeMessage(string $iniKey): string
    {
        return (new AdminUiTextCatalogService())->translate('upload_file_too_large', 'en', [
            'limit' => $this->formatIniSize((string) ini_get($iniKey)),
        ]);
    }

    private function selectedCategoryNotOwnedMessage(): string
    {
        return (new AdminUiTextCatalogService())->translate('selected_category_not_owned', 'en');
    }

    private function parseIniSizeToBytes(string $value): int
    {
        $normalized = trim($value);

        if ($normalized === '') {
            return 0;
        }

        $unit = strtoupper(substr($normalized, -1));
        $size = (float) $normalized;

        return match ($unit) {
            'G'     => (int) round($size * 1024 ** 3),
            'M'     => (int) round($size * 1024 ** 2),
            'K'     => (int) round($size * 1024),
            default => (int) round($size),
        };
    }

    private function formatIniSize(string $value): string
    {
        $normalized = strtoupper(trim($value));

        return $normalized !== '' ? $normalized : '0';
    }

    private function createSchema($db): void
    {
        $db->query('
            CREATE TABLE IF NOT EXISTS admin (
                id INTEGER PRIMARY KEY,
                username VARCHAR(50) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                contact_url VARCHAR(500) DEFAULT NULL,
                social_page_link VARCHAR(500) DEFAULT NULL,
                app_link_store_normal VARCHAR(500) DEFAULT NULL,
                app_link_store_kiosk VARCHAR(500) DEFAULT NULL,
                app_link_local_normal VARCHAR(500) DEFAULT NULL,
                app_link_local_kiosk VARCHAR(500) DEFAULT NULL,
                activation_url VARCHAR(500) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS cafes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(6) DEFAULT NULL UNIQUE,
                username VARCHAR(50) NOT NULL UNIQUE,
                phone VARCHAR(30) NOT NULL,
                person_name VARCHAR(150) NOT NULL,
                cafe_name VARCHAR(150) DEFAULT NULL,
                slogan VARCHAR(255) DEFAULT NULL,
                password_hash VARCHAR(255) NOT NULL,
                logo_path VARCHAR(255) DEFAULT NULL,
                currency_name VARCHAR(6) NOT NULL DEFAULT "USD",
                theme_style VARCHAR(20) NOT NULL DEFAULT "theme1",
                address_text VARCHAR(255) DEFAULT NULL,
                location_url VARCHAR(500) DEFAULT NULL,
                extra_fee_enabled INTEGER NOT NULL DEFAULT 0,
                extra_fee_type VARCHAR(20) DEFAULT NULL,
                extra_fee_value DECIMAL(10,2) DEFAULT NULL,
                menu_updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                status VARCHAR(20) NOT NULL DEFAULT "active",
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cafe_id INTEGER NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                icon_path VARCHAR(255) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS menu_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cafe_id INTEGER NOT NULL,
                category_id INTEGER DEFAULT NULL,
                price DECIMAL(10,2) NOT NULL,
                image_path VARCHAR(255) DEFAULT NULL,
                is_available INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS cafe_languages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cafe_id INTEGER NOT NULL,
                language_code VARCHAR(10) NOT NULL,
                sort_order INTEGER NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS category_translations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                category_id INTEGER NOT NULL,
                language_code VARCHAR(10) NOT NULL,
                name VARCHAR(100) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS menu_item_translations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                menu_item_id INTEGER NOT NULL,
                language_code VARCHAR(10) NOT NULL,
                name VARCHAR(150) NOT NULL,
                description TEXT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');

        $db->query('
            CREATE TABLE IF NOT EXISTS cafe_fee_translations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cafe_id INTEGER NOT NULL,
                language_code VARCHAR(10) NOT NULL,
                label VARCHAR(100) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
    }

    private function seedSuperAdmin($db): void
    {
        $db->table('admin')->insert([
            'id'             => 1,
            'username'       => 'vosidiy',
            'password_hash'  => password_hash('123', PASSWORD_DEFAULT),
            'activation_url' => 'http://t.me/cafemenu_uz?direct',
        ]);
    }

    private function setActivationUrl($db, string $activationUrl): void
    {
        $db->table('admin')->where('id', 1)->update([
            'activation_url' => $activationUrl,
        ]);
    }

    private function setLandingLinks($db, array $links): void
    {
        $db->table('admin')->where('id', 1)->update($links);
    }
}
