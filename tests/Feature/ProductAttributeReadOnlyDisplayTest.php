<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Schemas\ProductAttributeReadOnlySection;
use App\Filament\Resources\ProductVariants\Pages\CreateProductVariant;
use App\Filament\Resources\ProductVariants\Pages\EditProductVariant;
use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Models\CategoryAttributeDefinition;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\ProductAttributeWriteService;
use Database\Seeders\RoleSeeder;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Isolated SQLite-memory fixtures only; no persistent configuration changes. */
class ProductAttributeReadOnlyDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        if (getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
            || getenv('DB_URL') || getenv('APP_ENV') !== 'testing') {
            throw new \RuntimeException('Explicit SQLite-memory test environment required before boot.');
        }
        $app = parent::createApplication();
        $connection = $app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:'
            || $connection->getConfig('url')) {
            throw new \RuntimeException('SQLite-memory connection required before fixtures.');
        }
        foreach ($connection->getPdo()->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC) as $database) {
            if ($database['file'] !== '') {
                throw new \RuntimeException('Persistent SQLite database forbidden.');
            }
        }
        $app['config']->set('database.connections', ['sqlite' => $connection->getConfig()]);

        return $app;
    }

    protected function tearDown(): void
    {
        Auth::clearResolvedInstance('auth');
        parent::tearDown();
    }

    private function authorize(bool $allowed = true): void
    {
        Auth::swap(new class($allowed)
        {
            public function __construct(private bool $allowed) {}

            public function user(): object
            {
                return new class($this->allowed)
                {
                    public function __construct(private bool $allowed) {}

                    public function hasAnyRole(array $roles): bool
                    {
                        return $roles === ['admin', 'manager'] && $this->allowed;
                    }
                };
            }
        });
    }

    private function product(): Product
    {
        $product = new Product;
        $product->exists = true;

        return $product;
    }

    private function field(array $overrides = []): array
    {
        return array_replace([
            'code' => 'test', 'label' => 'Attribut', 'level' => 'product',
            'input_type' => 'text', 'options' => null, 'is_required' => false,
            'has_value_row' => true, 'raw_value' => '0', 'validation_state' => 'valid',
        ], $overrides);
    }

    private function render(array $data): string
    {
        $compiler = new BladeCompiler(new Filesystem, sys_get_temp_dir());
        $compiled = $compiler->compileString(file_get_contents(
            dirname(__DIR__, 2).'/resources/views/filament/products/attribute-read-only-section.blade.php',
        ));
        extract($data, EXTR_SKIP);
        $__env = new Factory(
            new EngineResolver,
            new FileViewFinder(new Filesystem, []),
            new Dispatcher,
        );
        ob_start();
        try {
            eval('?>'.$compiled);

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function test_single_preparation_projection_order_and_no_model_mutation(): void
    {
        $this->authorize();
        $product = $this->product();
        $before = serialize($product);
        $fields = [$this->field(['code' => 'second', 'fingerprint' => 'secret']),
            $this->field(['code' => 'first', 'input_type' => 'select', 'options' => ['x']])];
        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->once())->method('prepareFields')->with($this->identicalTo($product))
            ->willReturn(['fingerprint' => 'secret', 'fields' => $fields]);
        $service->expects($this->never())->method('save');
        $data = ProductAttributeReadOnlySection::displayData($product, $service);
        $this->assertFalse($data['error']);
        $this->assertSame(['second', 'first'], array_column($data['fields'], 'code'));
        $this->assertStringNotContainsString('fingerprint', json_encode($data));
        $this->assertStringNotContainsString('secret', $this->render($data));
        $this->assertSame($before, serialize($product));
    }

    public function test_explicit_block_construction_prepares_once_and_exposes_only_display_data(): void
    {
        [$product] = $this->displayFixture();
        $page = new EditProduct;
        $schema = Schema::make($page)->model($product)->operation('edit');
        $this->assertSame($product, $schema->getRecord(withParentComponentRecord: false));
        $this->assertSame($page, $schema->getLivewire());
        $this->assertSame('edit', $schema->getOperation());

        $expectedFields = [
            $this->field(['code' => 'second', 'label' => 'Texte brut', 'raw_value' => '  raw  ']),
            $this->field(['code' => 'first', 'label' => 'Choix', 'input_type' => 'select',
                'options' => ['x', '0'], 'is_required' => true, 'raw_value' => '0']),
        ];
        $fields = $expectedFields;
        $fields[0]['fingerprint'] = 't01-field-fingerprint-secret';
        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->once())->method('prepareFields')
            ->with($this->callback(function (Product $preparedProduct) use ($product): bool {
                $this->assertNotSame($product, $preparedProduct);
                $this->assertTrue($preparedProduct->exists);
                $this->assertSame($product->getKey(), $preparedProduct->getKey());
                $this->assertSame($product->category_id, $preparedProduct->category_id);
                $this->assertSame($product->activity, $preparedProduct->activity);

                return true;
            }))
            ->willReturn(['fingerprint' => 't01-root-fingerprint-secret', 'fields' => $fields]);
        $service->expects($this->never())->method('save');
        $service->expects($this->never())->method('activeValues');
        $this->app->instance(ProductAttributeWriteService::class, $service);

        // Count only this explicit construction, including the subsequent public data inspection.
        $components = ProductAttributeReadOnlySection::components($schema);
        $this->assertCount(1, $components);
        $this->assertInstanceOf(View::class, $components[0]);
        $this->assertSame('filament.products.attribute-read-only-section', $components[0]->getView());
        $data = $components[0]->getViewData();
        $this->assertFalse($data['error']);
        $this->assertSame($expectedFields, $data['fields']);
        $this->assertArrayNotHasKey('fingerprint', $data);
        foreach ($data['fields'] as $field) {
            $this->assertArrayNotHasKey('fingerprint', $field);
        }
        $serialized = json_encode($data, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('t01-root-fingerprint-secret', $serialized);
        $this->assertStringNotContainsString('t01-field-fingerprint-secret', $serialized);
    }

    public function test_explicit_block_uses_persisted_context_and_preserves_dirty_product(): void
    {
        [$product] = $this->displayFixture();
        $otherCategory = Category::factory()->create([
            'name' => 'Unsaved category', 'slug' => 'unsaved-category', 'activity' => 'sport',
        ]);
        $product->load('category');
        $this->assertTrue($product->exists);
        $this->assertFalse($product->isDirty());
        $this->assertTrue($product->relationLoaded('category'));
        $category = $product->getRelation('category');
        $this->assertInstanceOf(Category::class, $category);
        $persistedCategoryId = $product->category_id;
        $this->assertSame($persistedCategoryId, $category->getKey());
        $this->assertSame('sport', $product->activity);
        $this->assertNotSame($persistedCategoryId, $otherCategory->getKey());
        $originalBeforeChanges = $product->getRawOriginal();

        $product->category_id = $otherCategory->getKey();
        $product->activity = 'bebe';
        $this->assertTrue($product->isDirty('category_id'));
        $this->assertTrue($product->isDirty('activity'));
        $this->assertSame($originalBeforeChanges, $product->getRawOriginal());

        $page = new EditProduct;
        $schema = Schema::make($page)->model($product)->operation('edit');
        $this->assertSame($product, $schema->getRecord());
        $this->assertSame($product, $schema->getRecord(withParentComponentRecord: false));
        $this->assertSame($page, $schema->getLivewire());
        $this->assertSame('edit', $schema->getOperation());

        $attributesBefore = $product->getAttributes();
        $originalBefore = $product->getRawOriginal();
        $dirtyBefore = $product->getDirty();
        $relationsBefore = $product->getRelations();
        $relationSnapshots = [];
        foreach ($relationsBefore as $name => $relation) {
            $relationSnapshots[$name] = serialize($relation);
        }
        $timestampColumns = [$product->getCreatedAtColumn(), $product->getUpdatedAtColumn()];
        foreach ($timestampColumns as $column) {
            $this->assertArrayHasKey($column, $attributesBefore);
            $this->assertNotNull($attributesBefore[$column]);
        }

        $preparedProducts = [];
        $expectedFields = [$this->field()];
        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->once())->method('prepareFields')
            ->willReturnCallback(function (Product $preparedProduct) use (&$preparedProducts, $expectedFields): array {
                // Capture values at entry; assert outside the block's Throwable handler.
                $preparedProducts[] = [
                    'instance' => $preparedProduct, 'exists' => $preparedProduct->exists,
                    'key' => $preparedProduct->getKey(), 'category_id' => $preparedProduct->category_id,
                    'activity' => $preparedProduct->activity,
                ];

                return ['fingerprint' => 't04-server-only', 'fields' => $expectedFields];
            });
        $service->expects($this->never())->method('save');
        $service->expects($this->never())->method('activeValues');
        $this->app->instance(ProductAttributeWriteService::class, $service);

        $components = ProductAttributeReadOnlySection::components($schema);
        $this->assertCount(1, $components);
        $this->assertInstanceOf(View::class, $components[0]);
        $data = $components[0]->getViewData();
        $this->assertFalse($data['error']);
        $this->assertSame($expectedFields, $data['fields']);
        $this->assertCount(1, $preparedProducts);
        $prepared = $preparedProducts[0];
        $this->assertNotSame($product, $prepared['instance']);
        $this->assertTrue($prepared['exists']);
        $this->assertSame($product->getKey(), $prepared['key']);
        $this->assertSame($persistedCategoryId, $prepared['category_id']);
        $this->assertSame('sport', $prepared['activity']);

        $this->assertSame($product, $schema->getRecord());
        $this->assertSame($product, $schema->getRecord(withParentComponentRecord: false));
        $this->assertSame($attributesBefore, $product->getAttributes());
        $this->assertSame($originalBefore, $product->getRawOriginal());
        $this->assertSame($dirtyBefore, $product->getDirty());
        $this->assertTrue($product->isDirty('category_id'));
        $this->assertTrue($product->isDirty('activity'));
        $this->assertSame($otherCategory->getKey(), $product->category_id);
        $this->assertSame('bebe', $product->activity);
        $this->assertSame($relationsBefore, $product->getRelations());
        foreach ($relationsBefore as $name => $relation) {
            $this->assertTrue($product->relationLoaded($name));
            $this->assertSame($relation, $product->getRelation($name));
            $this->assertSame($relationSnapshots[$name], serialize($product->getRelation($name)));
        }
        $this->assertSame($category, $product->getRelation('category'));
        $this->assertSame($persistedCategoryId, $product->getRelation('category')->getKey());
        $attributesAfter = $product->getAttributes();
        foreach ($timestampColumns as $column) {
            $this->assertSame($attributesBefore[$column], $attributesAfter[$column]);
        }
    }

    public function test_explicit_block_after_unsaved_form_category_change_uses_persisted_category(): void
    {
        [$product] = $this->displayFixture();
        $productId = $product->getKey();
        $persistedCategoryId = $product->category_id;

        $otherCategory = Category::factory()->create([
            'name' => 'Unsaved category',
            'slug' => 'unsaved-category',
            'activity' => 'sport',
        ]);
        $otherCategoryId = $otherCategory->getKey();

        $this->assertNotSame($persistedCategoryId, $otherCategoryId);

        $page = Livewire::test(EditProduct::class, ['record' => $productId])
            ->assertSuccessful();

        $page->fillForm(['category_id' => $otherCategoryId]);

        $livewire = $page->instance();
        $this->assertInstanceOf(EditProduct::class, $livewire);
        $this->assertIsArray($livewire->data);
        $this->assertArrayHasKey('category_id', $livewire->data);
        $this->assertTrue(
            is_int($livewire->data['category_id'])
            || is_string($livewire->data['category_id']),
        );
        $this->assertSame(
            (string) $otherCategoryId,
            (string) $livewire->data['category_id'],
        );
        $formCategoryBefore = $livewire->data['category_id'];

        // Resolve the actual page form before observing the explicit construction.
        $schema = $livewire->form;
        $this->assertInstanceOf(Schema::class, $schema);
        $this->assertSame($livewire, $schema->getLivewire());
        $this->assertSame('edit', $schema->getOperation());

        $record = $schema->getRecord();
        $this->assertInstanceOf(Product::class, $record);
        $this->assertTrue($record->exists);
        $this->assertSame($productId, $record->getKey());
        $this->assertSame($livewire->getRecord(), $record);

        // Accessing the Schema must not have reset the unsaved form category.
        $this->assertSame(
            $formCategoryBefore,
            $livewire->data['category_id'],
        );

        $marker = 't02-explicit-reconstruction-only';
        $expectedFields = [
            $this->field([
                'code' => 't02_explicit_reconstruction',
                'raw_value' => $marker,
            ]),
        ];
        $preparedProducts = [];

        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->once())->method('prepareFields')
            ->willReturnCallback(function (Product $preparedProduct) use (
                &$preparedProducts,
                $expectedFields,
            ): array {
                // Assert captured arguments after leaving the Throwable handler.
                $preparedProducts[] = [
                    'instance' => $preparedProduct,
                    'exists' => $preparedProduct->exists,
                    'key' => $preparedProduct->getKey(),
                    'category_id' => $preparedProduct->category_id,
                    'activity' => $preparedProduct->activity,
                ];

                return [
                    'fingerprint' => 't02-server-only',
                    'fields' => $expectedFields,
                ];
            });
        $service->expects($this->never())->method('save');
        $service->expects($this->never())->method('activeValues');
        $this->app->instance(ProductAttributeWriteService::class, $service);

        // This call is the reconstruction under test, independently of fillForm().
        $components = ProductAttributeReadOnlySection::components($schema);

        $this->assertCount(1, $components);
        $this->assertInstanceOf(View::class, $components[0]);
        $this->assertSame(
            'filament.products.attribute-read-only-section',
            $components[0]->getView(),
        );

        $data = $components[0]->getViewData();
        $this->assertFalse($data['error']);
        $this->assertSame($expectedFields, $data['fields']);
        $this->assertSame($marker, $data['fields'][0]['raw_value']);

        $this->assertCount(1, $preparedProducts);
        $prepared = $preparedProducts[0];
        $this->assertNotSame($record, $prepared['instance']);
        $this->assertTrue($prepared['exists']);
        $this->assertSame($productId, $prepared['key']);
        $this->assertSame($persistedCategoryId, $prepared['category_id']);
        $this->assertSame('sport', $prepared['activity']);

        $this->assertSame($record, $schema->getRecord());
        $this->assertSame($formCategoryBefore, $livewire->data['category_id']);
        $this->assertSame(
            (string) $otherCategoryId,
            (string) $livewire->data['category_id'],
        );

        // Independent persisted-state observation; do not refresh the page record.
        $persisted = Product::query()->findOrFail($productId);
        $this->assertSame($persistedCategoryId, $persisted->category_id);
        $this->assertSame('sport', $persisted->activity);
    }

    public static function rawStates(): array
    {
        return [
            [false, null, 'absent', 'Absence de ligne'],
            [true, null, 'valid', 'NULL'],
            [true, '', 'invalid', 'Chaîne vide'],
            [true, '0', 'valid', '>0</dd>'],
            [true, '<script>alert(1)</script>', 'invalid', '&lt;script&gt;'],
            [true, '  raw  ', 'valid', '>  raw  </dd>'],
        ];
    }

    #[DataProvider('rawStates')]
    public function test_raw_values_states_and_escaping(bool $row, ?string $raw, string $state, string $expected): void
    {
        $html = $this->render(['error' => false, 'fields' => [$this->field([
            'has_value_row' => $row, 'raw_value' => $raw, 'validation_state' => $state,
            'label' => '<img src=x>', 'code' => '<b>code</b>', 'options' => ['<svg>'],
        ])]]);
        $this->assertStringContainsString($expected, $html);
        $this->assertStringContainsString($state, $html);
        $this->assertStringContainsString('&lt;img src=x&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<svg>', $html);
        $this->assertStringNotContainsString('<b>code</b>', $html);
    }

    public function test_empty_and_controlled_error_are_distinct(): void
    {
        $this->authorize();
        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->once())->method('prepareFields')
            ->willReturn(['fingerprint' => 'secret', 'fields' => []]);
        $empty = ProductAttributeReadOnlySection::displayData($this->product(), $service);
        $this->assertStringContainsString('Aucun attribut', $this->render($empty));
        $failing = $this->createMock(ProductAttributeWriteService::class);
        $failing->expects($this->once())->method('prepareFields')
            ->willThrowException(new \RuntimeException('internal secret'));
        $error = ProductAttributeReadOnlySection::displayData($this->product(), $failing);
        $this->assertSame(['fields' => [], 'error' => true], $error);
        $this->assertStringContainsString('Impossible', $this->render($error));
        $this->assertStringNotContainsString('internal secret', $this->render($error));
    }

    public function test_denied_access_and_unpersisted_product_never_prepare(): void
    {
        $service = $this->createMock(ProductAttributeWriteService::class);
        $service->expects($this->never())->method('prepareFields');
        $this->authorize(false);
        $this->assertTrue(ProductAttributeReadOnlySection::displayData($this->product(), $service)['error']);
        $this->authorize();
        $this->assertTrue(ProductAttributeReadOnlySection::displayData(new Product, $service)['error']);
    }

    public function test_creation_schema_has_no_block(): void
    {
        $schema = $this->createStub(Schema::class);
        $schema->method('getRecord')->willReturn(null);
        $schema->method('getOperation')->willReturn('create');
        $this->assertSame([], ProductAttributeReadOnlySection::components($schema));
    }

    private function displayFixture(string $role = 'manager'): array
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        if ($role !== 'none') {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $user->assignRole($role);
        }
        $this->actingAs($user);
        $category = Category::factory()->create([
            'name' => 'Checkpoint display', 'slug' => 'checkpoint-display', 'activity' => 'sport',
        ]);
        $product = Product::factory()->create([
            'activity' => 'sport', 'category_id' => $category->id,
            'type' => 'Player Version', 'taille' => 'M', 'equipe' => 'Initiale', 'stock' => 0,
        ]);
        $definition = AttributeDefinition::create([
            'code' => 'checkpoint_display', 'label' => '<img src=x onerror=alert(1)>',
            'activity' => 'sport', 'level' => 'product', 'input_type' => 'text',
            'options' => null, 'is_required' => false, 'applicability_mode' => 'category',
        ]);
        CategoryAttributeDefinition::create([
            'category_id' => $category->id, 'attribute_definition_id' => $definition->id,
            'include_descendants' => false,
        ]);
        ProductAttributeValue::create([
            'product_id' => $product->id, 'attribute_definition_id' => $definition->id,
            'value' => '<script>checkpoint_attack</script>',
        ]);
        config(['attribute_writing.direct' => [$definition->code]]);

        return [$product, $definition];
    }

    private function businessSnapshot(): array
    {
        $result = [];
        foreach (['products', 'product_variants', 'product_attribute_values',
            'product_variant_attribute_values', 'attribute_definitions', 'categories',
            'category_attribute_definition'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $result;
    }

    public function test_livewire_render_is_read_only_escaped_and_uses_persisted_context(): void
    {
        [$product] = $this->displayFixture();
        $other = Category::factory()->create([
            'name' => 'Unsaved category', 'slug' => 'unsaved-category', 'activity' => 'sport',
        ]);
        $before = $this->businessSnapshot();
        $dml = [];
        DB::listen(function ($query) use (&$dml): void {
            if (preg_match('/\A\s*(insert|update|delete|replace)\b/i', $query->sql)
                && preg_match('/\b(products|product_variants|product_attribute_values|product_variant_attribute_values|attribute_definitions|categories|category_attribute_definition)\b/i', $query->sql)) {
                $dml[] = $query->sql;
            }
        });
        $page = Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertSuccessful()
            ->assertSee('Attributs génériques — lecture seule')
            ->assertSee('&lt;script&gt;checkpoint_attack&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
            ->assertDontSee('<script>checkpoint_attack</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false);
        $page->fillForm(['category_id' => $other->id])->assertSee('checkpoint_attack');
        $this->assertSame($before, $this->businessSnapshot());
        $this->assertSame([], $dml);
        $state = $page->instance()->form->getState();
        $this->assertArrayNotHasKey('checkpoint_display', $state);
        $this->assertArrayNotHasKey('fields', $state);
        $this->assertArrayNotHasKey('fingerprint', $state);
        $fingerprint = app(ProductAttributeWriteService::class)->prepareFields($product)['fingerprint'];
        $this->assertStringNotContainsString($fingerprint, $page->html());
        $this->assertStringNotContainsString($fingerprint, json_encode($page->snapshot));
        $this->assertStringNotContainsString('fingerprint', json_encode($page->snapshot));
    }

    public function test_livewire_payload_cannot_write_generic_values_and_historical_save_survives(): void
    {
        [$product, $definition] = $this->displayFixture();
        $before = ProductAttributeValue::where('attribute_definition_id', $definition->id)->first()->getAttributes();
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->set('data.checkpoint_display', 'injected')
            ->set('data.fields', [['code' => $definition->code, 'raw_value' => 'injected']])
            ->set('data.fingerprint', 'client-forged')
            ->fillForm(['taille' => 'L', 'equipe' => 'Historique modifiée'])
            ->call('save')->assertHasNoFormErrors();
        $product->refresh();
        $this->assertSame('L', $product->taille);
        $this->assertSame('Historique modifiée', $product->equipe);
        $this->assertArrayNotHasKey('checkpoint_display', $product->getAttributes());
        $this->assertSame($before, ProductAttributeValue::where('attribute_definition_id', $definition->id)->first()->getAttributes());
        $this->assertSame([], config('attribute_writing.variant_direct'));
    }

    public static function displayRoles(): array
    {
        return [['admin', true], ['manager', true], ['viewer', false], ['chauffeur', false], ['none', false]];
    }

    #[DataProvider('displayRoles')]
    public function test_livewire_existing_edit_authorizations(string $role, bool $allowed): void
    {
        [$product] = $this->displayFixture($role);
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        if ($allowed) {
            $page->assertSuccessful()->assertSee('Attributs génériques — lecture seule');
        } else {
            $page->assertForbidden();
        }
    }

    public function test_livewire_create_and_variant_paths_have_no_block(): void
    {
        [$product] = $this->displayFixture();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        Livewire::test(CreateProduct::class)->assertSuccessful()->assertDontSee('Attributs génériques — lecture seule');
        Livewire::test(CreateProductVariant::class)->assertSuccessful()->assertDontSee('Attributs génériques — lecture seule');
        Livewire::test(EditProductVariant::class, ['record' => $variant->id])
            ->assertSuccessful()->assertDontSee('Attributs génériques — lecture seule');
    }

    public function test_livewire_empty_admissions_and_invalid_context_have_distinct_messages(): void
    {
        [$product] = $this->displayFixture();
        config(['attribute_writing.direct' => []]);
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertSee('Aucun attribut générique admis et applicable à ce produit.');
        config(['attribute_writing.direct' => ['taille']]);
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertSee('Impossible d’afficher les attributs génériques pour ce produit.')
            ->assertDontSee('Aucun attribut générique')
            ->assertDontSee('checkpoint_attack')
            ->assertDontSee('Régime d’écriture invalide');
    }
}
