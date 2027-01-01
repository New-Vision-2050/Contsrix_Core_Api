<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Closure;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Ecommerce\Banner\Models\Banner;
use Modules\Ecommerce\Banner\Models\Feature;
use Modules\Ecommerce\Banner\Models\StoreBranch;
use Modules\Ecommerce\Coupon\Models\Coupon;
use Modules\Ecommerce\DealDay\Models\DealDay;
use Modules\Ecommerce\EcoBrand\Models\EcoBrand;
use Modules\Ecommerce\EcoCategory\Models\EcoCategory;
use Modules\Ecommerce\EcoProduct\Models\EcoProduct;
use Modules\Ecommerce\FeatureDeal\Models\FeatureDeal;
use Modules\Ecommerce\FlashDeal\Models\FlashDeal;
use Modules\Ecommerce\Page\Models\Page;
use Modules\Ecommerce\SocialMedia\Models\SocialMedia;
use Modules\Ecommerce\Warehous\Models\Warehous;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\SocialIcon\Models\SocialIcon;

/** The dashboard of the online store. Pictures are added from the screens. Orders are not changed from the chat. */
class Store
{
    private const PLACES = ['home', 'discount', 'new_arrival', 'contact_us', 'about_us'];

    private const PAGES = [
        'terms_conditions', 'privacy_policy', 'refund_policy', 'return_policy', 'cancellation_policy', 'shipping_policy', 'about_us', 'company_reliability',
    ];

    public function __construct(private readonly Lookups $lookups) {}

    /** @return list<Record> */
    public function records(): array
    {
        $routes = fn (string $path, string $edit = 'PUT') => Record::routes("ecommerce/dashboard/{$path}", $edit);
        $own = fn (string $model): Closure => $this->lookups->own($model)->query;
        $name = [Field::translated('name', 'name.ar', 'ar'), Field::translated('name', 'name.en', 'en')];
        $description = [Field::translated('description', 'description.ar', 'ar'), Field::translated('description', 'description.en', 'en')];
        $active = Field::yesNo('active', 'is_active', default: true);
        $products = Field::lookups('products', $this->lookups->own(EcoProduct::class), 'product_ids', fn ($deal) => $deal->products()->get()->modelKeys());
        $below = fn (?string $param) => new Lookup(fn (Viewer $viewer, array $params) => $this->lookups->own(EcoCategory::class)->query->__invoke($viewer)
            ->when($params !== [], fn ($query) => $query->where('parent_id', $param === null ? null : ($params[$param] ?? 0))));

        $point = fn (string $column) => Field::silent(
            $column,
            fn (Warehous $warehouse) => $warehouse->getAttribute($column) === null ? null : (float) $warehouse->getAttribute($column),
            fn (array $params) => ($value = $this->lookups->ofCity($column)($params)) === null ? null : (float) $value,
        )->follows('city_id');

        // One page of settings holds the banners, features and branches, with the same buttons.
        $ofPageSettings = [
            'list' => [Permission::ECOMMERCE_BANNER_LIST()],
            'add' => [Permission::ECOMMERCE_BANNER_CREATE()],
            'edit' => [Permission::ECOMMERCE_BANNER_UPDATE()],
            'is_active' => [Permission::ECOMMERCE_BANNER_ACTIVATE()],
        ];

        return [
            new Record('store_category', $routes('categories', 'POST'), $own(EcoCategory::class), [
                ...$name,
                Field::lookup('parent', $this->lookups->own(EcoCategory::class), 'parent_id'),
                Field::number('priority'),
            ], guard: $this->lookups->guardTree(...)),
            new Record('brand', $routes('brands', 'POST'), $own(EcoBrand::class), [...$name, ...$description, $active->through('PATCH ecommerce/dashboard/brands/{id}/toggle-active')]),
            new Record('warehouse', Record::routes('ecommerce/warehouses'), $own(Warehous::class), [
                Field::text('name'),
                Field::yesNo('default', 'is_default', default: false),
                Field::lookup('country', $this->lookups->countries(), default: fn () => tenant('country_id')),
                Field::lookup('city', $this->lookups->cities())->follows('country_id'),
                Field::text('district'),
                Field::text('street'),
                $point('latitude'),
                $point('longitude'),
            ]),
            new Record('product', $routes('products', 'POST'), $own(EcoProduct::class), [
                ...$name,
                ...$description,
                Field::lookup('category', $below(null)),
                Field::lookup('sub_category', $below('category_id'))->follows('category_id'),
                Field::lookup('brand', $this->lookups->own(EcoBrand::class)),
                Field::choice('type', ['normal', 'digital'], default: 'normal'),
                Field::text('unit'),
                Field::text('sku'),
                Field::lookup('warehouse', $this->lookups->own(Warehous::class)),
                Field::choice('gender', ['all', 'male', 'female'], default: 'all'),
                Field::number('price'),
                Field::number('min_order_quantity', 1),
                Field::number('stock'),
                Field::choice('discount_type', ['percentage', 'amount']),
                Field::number('discount_value'),
                Field::number('vat_percentage'),
                Field::yesNo('price_includes_vat', default: false),
                Field::number('shipping_amount'),
                Field::yesNo('shipping_included', 'shipping_included_in_price', default: false),
                Field::yesNo('visible', 'is_visible', default: true),
                Field::yesNo('featured', 'is_featured', default: false),
                Field::silent('sub_sub_category_id')->follows('sub_category_id'),
                Field::silent('country_ids', fn (EcoProduct $product) => $product->countries()->get()->modelKeys()),
                ...array_map(fn (string $column) => Field::silent($column), ['video_url', 'meta_title', 'meta_description', 'meta_keywords']),
            ], buttons: ['is_visible' => [Permission::ECOMMERCE_PRODUCT_ACTIVATE()]]),
            new Record('coupon', $routes('coupons'), $own(Coupon::class), [
                Field::text('title'),
                Field::text('code'),
                Field::choice('coupon_type', ['discount_on_purchase', 'free_delivery', 'first_order'], default: 'discount_on_purchase'),
                Field::choice('discount_type', ['percentage' => 'percentage', 'fixed' => 'amount']),
                Field::number('discount_amount'),
                Field::number('min_purchase'),
                Field::number('max_discount'),
                Field::number('max_usage_per_user'),
                Field::date('start_date'),
                Field::date('expire_date'),
                $active,
            ], title: 'title', buttons: ['is_active' => [Permission::ECOMMERCE_COUPON_ACTIVATE()]], savesPart: true),
            new Record('feature_deal', $routes('feature_deals'), $own(FeatureDeal::class), [
                ...$name,
                Field::date('start_date'),
                Field::date('end_date'),
                Field::choice('discount_type', ['percentage', 'amount']),
                Field::number('discount_value'),
                $products,
                $active,
            ], buttons: ['is_active' => [Permission::ECOMMERCE_FEATURE_DEAL_ACTIVATE()]], savesPart: true),
            new Record('flash_deal', $routes('flash_deals', 'POST'), $own(FlashDeal::class), [
                ...$name,
                Field::date('start_date'),
                Field::date('end_date'),
                $products,
                $active->through('PATCH ecommerce/dashboard/flash_deals/{id}/toggle-status'),
            ], savesPart: true),
            new Record('deal_day', $routes('deal_days'), $own(DealDay::class), [
                ...$name,
                Field::lookup('product', $this->lookups->own(EcoProduct::class)),
                Field::choice('discount_type', ['percentage', 'amount']),
                Field::number('discount_value'),
                Field::date('date', 'date_offer'),
                $active->through('PATCH ecommerce/dashboard/deal_days/{id}/toggle-status'),
            ]),
            new Record('store_feature', $routes('features'), $own(Feature::class), [
                Field::text('title'),
                Field::text('description'),
                Field::choice('place', self::PLACES, 'type'),
                $active,
            ], title: 'title', buttons: $ofPageSettings, savesPart: true),
            new Record('store_branch', $routes('store-branches'), $own(StoreBranch::class), [
                Field::text('name'),
                Field::choice('place', self::PLACES, 'type', 'contact_us'),
                Field::lookup('country', $this->lookups->countries(), default: fn () => tenant('country_id')),
                Field::text('address'),
                Field::phone(),
                Field::email(),
                $active,
            ], buttons: $ofPageSettings, savesPart: true),
            new Record('store_social_link', $routes('social_media'), $own(SocialMedia::class), [
                Field::lookup('network', $this->lookups->shared(SocialIcon::class), 'social_icons_id'),
                Field::text('url'),
                $active,
            ], title: fn (SocialMedia $link) => trim(SocialIcon::query()->whereKey($link->social_icons_id)->value('name')." {$link->url}"), buttons: ['is_active' => [Permission::ECOMMERCE_SOCIAL_MEDIA_ACTIVATE()]], savesPart: true),
            new Record('store_page', $routes('pages'), $own(Page::class), [
                Field::choice('page', self::PAGES, 'type'),
                ...$description,
                Field::silent('company_id', default: fn () => tenant('id')),
            ], title: fn (Page $page) => __("assistant_records.option.{$page->type}"), detail: fn (Page $page) => [mb_strimwidth(strip_tags((string) $page->description), 0, 40, '…')], savesPart: true),
            new Record('store_banner', Record::routes('ecommerce/dashboard/banners', 'POST', ['edit', 'delete']), $own(Banner::class), [
                Field::choice('place', self::PLACES, 'type'),
                Field::text('url'),
                $active,
            ], title: fn (Banner $banner) => trim(__("assistant_records.option.{$banner->type}")." {$banner->url}"), buttons: ['is_active' => [Permission::ECOMMERCE_BANNER_ACTIVATE()]], savesPart: true),
        ];
    }
}
