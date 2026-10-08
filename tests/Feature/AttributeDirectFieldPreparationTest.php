<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\CategoryAttributeDefinition;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\ProductVariantAttributeValue;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Same isolated fixtures and inherited regressions as 2.6.28; no application/.env. */
class AttributeDirectFieldPreparationTest extends ProductVariantAttributeDirectWriteTest
{
    public static function fieldLevels(): array
    {
        return [['product'], ['variant']];
    }

    private function fieldService(string $level): mixed
    {
        return $level === 'product' ? $this->service : $this->variantService;
    }

    private function fieldOwner(string $level): Product|ProductVariant
    {
        if ($level === 'variant') {
            return $this->variant();
        }
        $owner = $this->product();
        $owner->save();

        return $owner;
    }

    private function fieldDefinition(string $level, array $overrides = [], bool $admit = true): AttributeDefinition
    {
        return $level === 'product'
            ? $this->definition($overrides, $admit)
            : $this->variantDefinition($overrides, $admit);
    }

    private function putFieldValue(string $level, Product|ProductVariant $owner, AttributeDefinition $definition, ?string $value): void
    {
        $class = $level === 'product' ? ProductAttributeValue::class : ProductVariantAttributeValue::class;
        $key = $level === 'product' ? 'product_id' : 'product_variant_id';
        $class::updateOrCreate([$key => $owner->id, 'attribute_definition_id' => $definition->id], ['value' => $value]);
    }

    private function modelState(Model $model): array
    {
        return [$model->getAttributes(), $model->getRawOriginal(), $model->getChanges(),
            $model->getRelations(), $model->exists, $model->wasRecentlyCreated];
    }

    #[DataProvider('fieldLevels')]
    public function test_field_structure_metadata_order_and_empty_registry(string $level): void
    {
        $owner = $this->fieldOwner($level);
        $service = $this->fieldService($level);
        $this->fieldDefinition($level, ['code' => 'fixture_unadmitted'], false);
        $empty = $service->prepareFields($owner);
        $this->assertSame(['fingerprint', 'fields'], array_keys($empty));
        $this->assertSame([], $empty['fields']);
        $this->assertSame($service->prepare($owner), $empty['fingerprint']);

        $this->fieldDefinition($level, ['code' => 'fixture_z', 'label' => ' Libellé é ',
            'input_type' => 'select', 'options' => ['É', '0', ' M '], 'is_required' => true]);
        $this->fieldDefinition($level, ['code' => 'fixture_a', 'activity' => null]);
        $result = $service->prepareFields($owner);
        $this->assertSame(['fingerprint', 'fields'], array_keys($result));
        $this->assertIsString($result['fingerprint']);
        $this->assertSame($service->prepare($owner), $result['fingerprint']);
        $this->assertTrue(array_is_list($result['fields']));
        $this->assertSame(['fixture_a', 'fixture_z'], array_column($result['fields'], 'code'));
        $this->assertSame([
            ['code' => 'fixture_a', 'label' => 'Fixture', 'level' => $level, 'input_type' => 'text',
                'options' => null, 'is_required' => false, 'has_value_row' => false,
                'raw_value' => null, 'validation_state' => 'absent'],
            ['code' => 'fixture_z', 'label' => ' Libellé é ', 'level' => $level, 'input_type' => 'select',
                'options' => ['É', '0', ' M '], 'is_required' => true, 'has_value_row' => false,
                'raw_value' => null, 'validation_state' => 'absent'],
        ], $result['fields']);
    }

    public static function fieldValueCases(): array
    {
        $cases = [
            'optional absence' => [false, null, false, 'text', null, 'absent', false],
            'required absence' => [false, null, true, 'text', null, 'absent', false],
            'optional SQL null' => [true, null, false, 'text', null, 'valid', false],
            'required SQL null' => [true, null, true, 'text', null, 'invalid', false],
            'optional empty' => [true, '', false, 'text', null, 'valid', false],
            'required empty' => [true, '', true, 'text', null, 'invalid', false],
            'optional whitespaces' => [true, " \t\u{00A0}\u{202F}", false, 'text', null, 'valid', false],
            'required whitespaces' => [true, " \t\u{00A0}\u{202F}", true, 'text', null, 'invalid', false],
            'raw Unicode spaces' => [true, "\u{00A0} A  é\u{00A0}B \u{3000}", false, 'text', null, 'valid', true],
            'BOM zero width' => [true, "\u{FEFF}\u{200B} A \u{200B}\u{FEFF}", false, 'text', null, 'valid', true],
            'text zero' => [true, '0', true, 'text', null, 'valid', true],
            'text 255' => [true, str_repeat('é', 255), false, 'text', null, 'valid', true],
            'text perimeter at storage limit' => [true, ' '.str_repeat('é', 253).' ', false, 'text', null, 'valid', true],
            'stored value outside options' => [true, str_repeat('é', 255), false, 'select', ['allowed'], 'invalid', false],
            'select zero' => [true, '0', true, 'select', ['É', '0'], 'valid', true],
            'select zero excluded' => [true, '0', false, 'select', ['É'], 'invalid', false],
            'select case' => [true, 'm', false, 'select', ['M'], 'invalid', false],
            'select spaces' => [true, ' M ', false, 'select', ['M'], 'invalid', false],
            'select accent' => [true, 'E', false, 'select', ['É'], 'invalid', false],
            'select 255' => [true, str_repeat('é', 255), false, 'select', [str_repeat('é', 255)], 'valid', true],
        ];
        // Stored 256 characters are possible in SQLite, but not PostgreSQL varchar(255).
        // The separate validation test exercises 256 through the existing pure validator.
        $result = [];
        foreach (['product', 'variant'] as $level) {
            foreach ($cases as $name => $case) {
                $result[$level.' '.$name] = [$level, ...$case];
            }
        }

        return $result;
    }

    #[DataProvider('fieldValueCases')]
    public function test_field_presence_state_raw_value_and_active_compatibility(
        string $level, bool $hasRow, ?string $raw, bool $required,
        string $type, ?array $options, string $state, bool $active,
    ): void {
        $definition = $this->fieldDefinition($level, ['is_required' => $required,
            'input_type' => $type, 'options' => $options]);
        $owner = $this->fieldOwner($level);
        if ($hasRow) {
            $this->putFieldValue($level, $owner, $definition, $raw);
        }
        $before = $this->rows();
        $field = $this->fieldService($level)->prepareFields($owner)['fields'][0];
        $this->assertSame($hasRow, $field['has_value_row']);
        $this->assertSame($raw, $field['raw_value']);
        $this->assertSame($state, $field['validation_state']);
        $this->assertSame($active ? [$definition->code => $raw] : [],
            $this->fieldService($level)->activeValues($owner));
        $this->assertSame($before, $this->rows());
    }

    #[DataProvider('fieldLevels')]
    public function test_field_validation_reuses_unicode_limit_without_persisting_normalization(string $level): void
    {
        $definition = $this->fieldDefinition($level);
        $owner = $this->fieldOwner($level);
        $this->putFieldValue($level, $owner, $definition, str_repeat('é', 255));
        $this->assertSame('valid', $this->fieldService($level)->prepareFields($owner)['fields'][0]['validation_state']);
        $this->assertSame(str_repeat('é', 255),
            $this->service->validateDirectValue($definition, ' '.str_repeat('é', 255).' '));
        $this->rejected(fn () => $this->service->validateDirectValue($definition, str_repeat('é', 256)));
        $this->rejected(fn () => $this->service->validateDirectValue($definition, "\xFF"));
    }

    #[DataProvider('fieldLevels')]
    public function test_field_applicability_conserves_hidden_rows_and_revalidates_reactivation(string $level): void
    {
        $definition = $this->fieldDefinition($level, ['activity' => null, 'applicability_mode' => 'category',
            'input_type' => 'select', 'options' => ['M']]);
        $owner = $this->fieldOwner($level);
        $this->putFieldValue($level, $owner, $definition, 'M');
        $association = CategoryAttributeDefinition::create(['category_id' => $this->category->id,
            'attribute_definition_id' => $definition->id, 'include_descendants' => false]);
        $service = $this->fieldService($level);
        $this->assertSame('valid', $service->prepareFields($owner)['fields'][0]['validation_state']);
        $child = $this->makeCategory(null, $this->category);
        if ($level === 'product') {
            $owner->category_id = $child->id;
        } else {
            Product::whereKey($owner->product_id)->update(['category_id' => $child->id]);
        }
        $before = $this->rows();
        $this->assertSame([], $service->prepareFields($owner)['fields']);
        $this->assertSame($before, $this->rows());
        $association->update(['include_descendants' => true]);
        $this->assertSame('valid', $service->prepareFields($owner)['fields'][0]['validation_state']);
        $definition->update(['options' => ['L']]);
        $this->assertSame('invalid', $service->prepareFields($owner)['fields'][0]['validation_state']);
        $this->assertSame([], $service->activeValues($owner));
        $definition->update(['activity' => 'other']);
        $this->assertSame([], $service->prepareFields($owner)['fields']);
        $definition->update(['activity' => null, 'applicability_mode' => 'activity']);
        $association->delete();
        $this->assertSame('invalid', $service->prepareFields($owner)['fields'][0]['validation_state']);
    }

    public static function fieldHistoricalCodes(): array
    {
        $cases = [];
        foreach (['product', 'variant'] as $level) {
            foreach (['season', 'taille', 'equipe', 'size', 'color', 'version'] as $code) {
                $cases[] = [$level, $code];
            }
        }

        return $cases;
    }

    #[DataProvider('fieldHistoricalCodes')]
    public function test_field_historical_admission_is_refused(string $level, string $code): void
    {
        $owner = $this->fieldOwner($level);
        $this->config->set('attribute_writing.'.($level === 'product' ? 'direct' : 'variant_direct'), [$code]);
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
    }

    #[DataProvider('fieldLevels')]
    public function test_field_wrong_level_and_bad_configuration_refused(string $level): void
    {
        $definition = $this->fieldDefinition($level, ['level' => $level === 'product' ? 'variant' : 'product']);
        $owner = $this->fieldOwner($level);
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
        $definition->update(['level' => $level, 'input_type' => 'select', 'options' => []]);
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
    }

    public function test_field_product_creation_and_variant_fresh_parent_context(): void
    {
        $this->definition(['code' => 'fixture_product', 'is_required' => true]);
        $this->variantDefinition(['code' => 'fixture_variant']);
        $new = $this->product();
        $state = $this->modelState($new);
        $this->assertSame('absent', $this->service->prepareFields($new)['fields'][0]['validation_state']);
        $this->assertSame($state, $this->modelState($new));
        $this->assertFalse($new->exists);

        $variant = $this->variant();
        $cached = $variant->product;
        $otherCategory = $this->makeCategory('other');
        Product::whereKey($cached->id)->update(['activity' => 'other', 'category_id' => $otherCategory->id]);
        $this->assertSame([], $this->variantService->prepareFields($variant)['fields']);
        $cached->activity = 'invented';
        $cached->category_id = null;
        $before = $this->modelState($cached);
        $this->variantDefinition(['code' => 'fixture_other', 'activity' => 'other']);
        $this->assertSame(['fixture_other'], array_column($this->variantService->prepareFields($variant)['fields'], 'code'));
        $this->assertSame($before, $this->modelState($cached));
        $this->assertSame($cached, $variant->getRelation('product'));
    }

    public static function fieldBadContexts(): array
    {
        $cases = [];
        foreach (['product', 'variant'] as $level) {
            foreach (['missing_category', 'unknown_category', 'incompatible', 'ancestor', 'cycle', 'activity'] as $change) {
                $cases[] = [$level, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('fieldBadContexts')]
    public function test_field_bad_context_is_refused_without_mutation(string $level, string $change): void
    {
        $owner = $this->fieldOwner($level);
        $parent = $level === 'product' ? $owner : Product::findOrFail($owner->product_id);
        match ($change) {
            'missing_category' => $parent->category_id = null,
            'unknown_category' => $parent->category_id = 999999,
            'incompatible' => $parent->category_id = $this->makeCategory('other')->id,
            'ancestor' => $this->category->update(['parent_id' => $this->makeCategory('other')->id]),
            'cycle' => $this->category->update(['parent_id' => $this->category->id]),
            'activity' => $parent->activity = '',
        };
        if ($level === 'variant' && ! in_array($change, ['ancestor', 'cycle'], true)) {
            if ($change === 'unknown_category') {
                // Existing FK prohibits an orphan; use a missing category to exercise refusal.
                $parent->category_id = null;
            }
            Product::whereKey($parent->id)->update(['category_id' => $parent->category_id, 'activity' => $parent->activity]);
        }
        $state = $this->modelState($owner);
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
        $this->assertSame($state, $this->modelState($owner));
    }

    public function test_field_variant_owner_identity_parent_and_disappearance_refused(): void
    {
        $this->rejected(fn () => $this->variantService->prepareFields(new ProductVariant));
        $variant = $this->variant();
        $originalId = $variant->id;
        $variant->id = $originalId + 1000;
        $this->rejected(fn () => $this->variantService->prepareFields($variant));
        $variant->id = $originalId;
        $originalParent = $variant->product_id;
        $variant->product_id = $originalParent + 1000;
        $this->rejected(fn () => $this->variantService->prepareFields($variant));
        $variant->product_id = $originalParent;
        $other = $this->variant();
        ProductVariant::whereKey($variant->id)->update(['product_id' => $other->product_id]);
        $this->rejected(fn () => $this->variantService->prepareFields($variant));
        $this->connection->table('product_variants')->where('id', $variant->id)->delete();
        $this->rejected(fn () => $this->variantService->prepareFields($variant));
        $this->connection->table('products')->where('id', $other->product_id)->delete();
        $this->rejected(fn () => $this->variantService->prepareFields($other));
    }

    #[DataProvider('fieldLevels')]
    public function test_field_connection_mismatch_is_refused(string $level): void
    {
        $owner = $this->fieldOwner($level);
        $other = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        $resolver = new ConnectionResolver(['direct_write' => $this->connection, 'other' => $other]);
        $resolver->setDefaultConnection('direct_write');
        Model::setConnectionResolver($resolver);
        $owner->setConnection('other');
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
    }

    public static function fieldChanges(): array
    {
        $cases = [];
        foreach (['product', 'variant'] as $level) {
            foreach (['definition', 'options', 'scope', 'mode', 'activity', 'registry', 'category', 'ancestor', 'association', 'owner', 'values'] as $change) {
                $cases[] = [$level, $change];
            }
        }
        $cases[] = ['variant', 'parent'];

        return $cases;
    }

    #[DataProvider('fieldChanges')]
    public function test_field_fingerprint_compatible_with_save_and_staleness(string $level, string $change): void
    {
        $definition = $this->fieldDefinition($level);
        $owner = $this->fieldOwner($level);
        $service = $this->fieldService($level);
        $prepared = $service->prepareFields($owner);
        $this->assertSame($service->prepare($owner), $prepared['fingerprint']);
        $service->save($owner, [$definition->code => 'old'], $prepared['fingerprint']);
        $token = $service->prepareFields($owner)['fingerprint'];
        $parentId = $level === 'product' ? $owner->id : $owner->product_id;
        match ($change) {
            'definition' => $definition->update(['is_required' => true]),
            'options' => $definition->update(['input_type' => 'select', 'options' => ['old', 'new']]),
            'scope' => $definition->update(['activity' => null]),
            'mode' => $definition->update(['applicability_mode' => 'category']),
            'activity' => Product::whereKey($parentId)->update(['activity' => 'other']),
            'registry' => $this->config->set('attribute_writing.'.($level === 'product' ? 'direct' : 'variant_direct'), []),
            'category' => Product::whereKey($parentId)->update(['category_id' => $this->makeCategory()->id]),
            'ancestor' => $this->category->update(['parent_id' => $this->makeCategory()->id]),
            'association' => CategoryAttributeDefinition::create(['category_id' => $this->category->id, 'attribute_definition_id' => $definition->id]),
            'owner' => $level === 'product' ? Product::whereKey($owner->id)->update(['nom' => 'changed'])
                : ProductVariant::whereKey($owner->id)->update(['sku' => 'changed']),
            'values' => $this->putFieldValue($level, $owner, $definition, 'concurrent'),
            'parent' => Product::whereKey($parentId)->update(['nom' => 'changed']),
        };
        $this->rejected(fn () => $service->save($owner, [$definition->code => 'new'], $token));
    }

    #[DataProvider('fieldLevels')]
    public function test_field_preparation_only_selects_and_preserves_models_relations_and_rows(string $level): void
    {
        $definition = $this->fieldDefinition($level);
        $owner = $this->fieldOwner($level);
        $this->putFieldValue($level, $owner, $definition, ' raw ');
        $related = $level === 'product' ? $owner->category : $owner->product;
        $related->name = 'unsaved relation';
        $owner->setRelation('fixture_relation', $related);
        $owner->stock = 999;
        $state = $this->modelState($owner);
        $relatedState = $this->modelState($related);
        $before = $this->rows();
        foreach ([Product::class, ProductVariant::class, ProductAttributeValue::class, ProductVariantAttributeValue::class] as $class) {
            $class::saving(fn () => throw new RuntimeException('Preparation must never save'));
        }
        $this->connection->enableQueryLog();
        $this->connection->flushQueryLog();
        $result = $this->fieldService($level)->prepareFields($owner);
        $queries = $this->connection->getQueryLog();
        $this->connection->disableQueryLog();
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/\A\s*select\b/i', $query['query']);
            $this->assertDoesNotMatchRegularExpression('/\bfor\s+update\b/i', $query['query']);
        }
        $valueTable = $level === 'product' ? 'product_attribute_values' : 'product_variant_attribute_values';
        $valueReads = array_filter($queries, fn ($q) => str_contains($q['query'], '"'.$valueTable.'"'));
        $this->assertCount(1, $valueReads, 'Projection and fingerprint must share one value read.');
        $this->assertSame(' raw ', $result['fields'][0]['raw_value']);
        $this->assertSame($state, $this->modelState($owner));
        $this->assertSame($relatedState, $this->modelState($related));
        $this->assertSame($before, $this->rows());
        $this->config->set('attribute_writing.'.($level === 'product' ? 'direct' : 'variant_direct'), ['season']);
        $this->connection->enableQueryLog();
        $this->connection->flushQueryLog();
        $this->rejected(fn () => $this->fieldService($level)->prepareFields($owner));
        foreach ($this->connection->getQueryLog() as $query) {
            $this->assertMatchesRegularExpression('/\A\s*select\b/i', $query['query']);
            $this->assertDoesNotMatchRegularExpression('/\bfor\s+update\b/i', $query['query']);
        }
        $this->connection->disableQueryLog();
        $this->assertSame($state, $this->modelState($owner));
        $this->assertSame($relatedState, $this->modelState($related));
    }

    public function test_field_preparations_keep_admission_fingerprints_independent(): void
    {
        $this->definition(['code' => 'fixture_product']);
        $this->variantDefinition(['code' => 'fixture_variant']);
        $product = $this->fieldOwner('product');
        $variant = $this->fieldOwner('variant');
        $productResult = $this->service->prepareFields($product);
        $this->config->set('attribute_writing.variant_direct', ['size']);
        $this->assertSame($productResult, $this->service->prepareFields($product));
        $this->config->set('attribute_writing.variant_direct', ['fixture_variant']);
        $variantResult = $this->variantService->prepareFields($variant);
        $this->config->set('attribute_writing.direct', ['season']);
        $this->assertSame($variantResult, $this->variantService->prepareFields($variant));
    }
}
