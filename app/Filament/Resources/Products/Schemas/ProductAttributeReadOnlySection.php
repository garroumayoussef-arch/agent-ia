<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\ProductAttributeWriteService;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Throwable;

final class ProductAttributeReadOnlySection
{
    public static function components(Schema $schema): array
    {
        $record = $schema->getRecord();
        if ($schema->getOperation() !== 'edit'
            || ! ($schema->getLivewire() instanceof EditProduct)
            || ! ($record instanceof Product) || ! $record->exists
            || ! ProductResource::canEdit($record)) {
            return [];
        }

        try {
            // A separate persisted instance excludes unsaved form state and preserves the page model.
            $persisted = $record->fresh();
            if (! ($persisted instanceof Product)) {
                throw new \RuntimeException('Missing persisted product.');
            }
            $data = self::displayData($persisted, app(ProductAttributeWriteService::class));
        } catch (Throwable) {
            $data = ['fields' => [], 'error' => true];
        }

        return [View::make('filament.products.attribute-read-only-section')
            ->viewData($data)
            ->dehydrated(false)
            ->saved(false)
            ->columnSpanFull()];
    }

    /** Server-only projection; never retain the preparation token in a component or view. */
    public static function displayData(Product $product, ProductAttributeWriteService $service): array
    {
        try {
            if (! $product->exists || ! ProductResource::canEdit($product)) {
                throw new \RuntimeException('Unauthorized persisted product.');
            }
            $fields = $service->prepareFields($product)['fields'];
            $keys = array_flip(['code', 'label', 'level', 'input_type', 'options',
                'is_required', 'has_value_row', 'raw_value', 'validation_state']);

            return ['fields' => array_map(
                static fn (array $field): array => array_intersect_key($field, $keys),
                $fields,
            ), 'error' => false];
        } catch (Throwable) {
            return ['fields' => [], 'error' => true];
        }
    }
}
