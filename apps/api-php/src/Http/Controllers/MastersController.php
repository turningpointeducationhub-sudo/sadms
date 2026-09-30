<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Crud;

/**
 * The nine lookup resources, each a Crud instance differing only in its
 * columns and validation rules.
 */
final class MastersController
{
    /** @var array<string,Crud> */
    private static array $resources = [];

    public static function for(string $resource): Crud
    {
        return self::$resources[$resource] ??= self::build($resource);
    }

    private static function build(string $resource): Crud
    {
        return match ($resource) {
            'categories' => new Crud(
                table: 'categories', label: 'Category',
                rules: [
                    'code' => 'required|string|max:20',
                    'name' => 'required|string|max:120',
                    'sortOrder' => 'nullable|int',
                    'imageUrl' => 'nullable|string|max:500',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code'],
                sortable: ['name', 'code', 'sort_order', 'created_at'],
                defaultSort: 'sort_order',
                counts: ['products' => ['products', 'category_id']],
            ),

            'brands' => new Crud(
                table: 'brands', label: 'Brand',
                rules: [
                    'code' => 'required|string|max:20',
                    'name' => 'required|string|max:120',
                    'company' => 'nullable|string|max:160',
                    'logoUrl' => 'nullable|string|max:500',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code', 'company'],
                sortable: ['name', 'code', 'created_at'],
                counts: ['products' => ['products', 'brand_id']],
            ),

            'units' => new Crud(
                table: 'units', label: 'Unit',
                rules: [
                    'code' => 'required|string|max:10',
                    'name' => 'required|string|max:60',
                    'decimalPlaces' => 'nullable|int|min:0|max:3',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code'],
                sortable: ['name', 'code', 'created_at'],
                counts: ['products' => ['products', 'unit_id']],
            ),

            'tax-rates' => new Crud(
                table: 'tax_rates', label: 'GST rate',
                rules: [
                    'name' => 'required|string|max:60',
                    'rate' => 'required|number|min:0|max:100',
                    'cessRate' => 'nullable|number|min:0|max:100',
                    'isDefault' => 'nullable|bool',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name'],
                sortable: ['name', 'rate', 'created_at'],
                defaultSort: 'rate',
                optionSublabel: null,
                // Uniqueness is on the rate, not a code.
                uniqueFields: [],
                counts: ['products' => ['products', 'tax_rate_id']],
            ),

            'areas' => new Crud(
                table: 'areas', label: 'Area',
                rules: [
                    'code' => 'required|string|max:20',
                    'name' => 'required|string|max:120',
                    'city' => 'nullable|string|max:80',
                    'stateCode' => 'nullable|string|max:2',
                    'pincode' => 'nullable|string|max:6',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code', 'city'],
                sortable: ['name', 'code', 'created_at'],
                counts: ['routes' => ['routes', 'area_id']],
            ),

            'routes' => new Crud(
                table: 'routes', label: 'Route',
                rules: [
                    'code' => 'required|string|max:20',
                    'name' => 'required|string|max:120',
                    'areaId' => 'nullable|uuid',
                    'visitDay' => 'nullable|int|min:1|max:7',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code'],
                sortable: ['name', 'code', 'visit_day', 'created_at'],
                // A beat with no shops means nobody is being visited — an
                // operational fact worth showing, not a blank column.
                counts: ['retailers' => ['retailers', 'route_id']],
                belongsTo: ['area' => ['areas', 'area_id']],
            ),

            'price-lists' => new Crud(
                table: 'price_lists', label: 'Price list',
                rules: [
                    'code' => 'required|string|max:20',
                    'name' => 'required|string|max:120',
                    'isDefault' => 'nullable|bool',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code'],
                sortable: ['name', 'code', 'created_at'],
            ),

            'banners' => new Crud(
                table: 'banners', label: 'Banner',
                rules: [
                    'title' => 'required|string|max:160',
                    'imageUrl' => 'required|string|max:500',
                    'linkUrl' => 'nullable|string|max:500',
                    'audience' => 'nullable|in:RETAILER,SALES_EXECUTIVE,BOTH',
                    'sortOrder' => 'nullable|int',
                    'validFrom' => 'nullable|date',
                    'validUntil' => 'nullable|date',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['title'],
                sortable: ['title', 'sort_order', 'created_at'],
                defaultSort: 'sort_order',
                optionLabel: 'title',
                optionSublabel: null,
                uniqueFields: [],
            ),

            'offers' => new Crud(
                table: 'offers', label: 'Offer',
                rules: [
                    'code' => 'required|string|max:30',
                    'name' => 'required|string|max:160',
                    'description' => 'nullable|string|max:500',
                    'type' => 'required|in:FLAT_DISCOUNT,PERCENT_DISCOUNT,BUY_X_GET_Y',
                    'value' => 'nullable|number|min:0',
                    'buyQuantity' => 'nullable|number|min:0',
                    'freeQuantity' => 'nullable|number|min:0',
                    'minOrderValue' => 'nullable|number|min:0',
                    'validFrom' => 'nullable|date',
                    'validUntil' => 'nullable|date',
                    'isActive' => 'nullable|bool',
                ],
                searchable: ['name', 'code'],
                sortable: ['name', 'code', 'created_at'],
            ),

            default => throw \App\Core\HttpException::notFound('Resource'),
        };
    }
}
