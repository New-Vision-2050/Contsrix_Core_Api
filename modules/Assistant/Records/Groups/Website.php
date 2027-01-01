<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Closure;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\WebsiteCMS\CategoryWebsiteCMS\Models\CategoryWebsiteCMS;
use Modules\WebsiteCMS\Founder\Models\Founder;
use Modules\WebsiteCMS\SocialMediaLink\Enums\SocialMediaType;
use Modules\WebsiteCMS\SocialMediaLink\Models\SocialMediaLink;
use Modules\WebsiteCMS\WebsiteAddress\Models\WebsiteAddress;
use Modules\WebsiteCMS\WebsiteIcon\Models\WebsiteIcon;
use Modules\WebsiteCMS\WebsiteNews\Models\WebsiteNews;
use Modules\WebsiteCMS\WebsiteProject\Models\WebsiteProject;
use Modules\WebsiteCMS\WebsiteProject\Models\WebsiteProjectDetail;
use Modules\WebsiteCMS\WebsiteProjectSetting\Models\WebsiteProjectSetting;
use Modules\WebsiteCMS\WebsiteService\Models\WebsiteService;

/** The content of the company's own website. What starts with a picture is added from its screen. */
class Website
{
    public function __construct(private readonly Lookups $lookups) {}

    /** @return list<Record> */
    public function records(): array
    {
        $own = fn (string $model): Closure => $this->lookups->own($model)->query;
        $both = fn (string $field) => [Field::translated($field, "{$field}_ar", 'ar'), Field::translated($field, "{$field}_en", 'en')];
        $changeOnly = ['edit', 'delete'];

        return [
            new Record('website_category', Record::routes('categories-website'), $own(CategoryWebsiteCMS::class), [
                ...$both('name'),
                Field::choice('category_type', ['1' => 'services', '2' => 'news']),
            ]),
            new Record('website_service', Record::routes('website-services'), $own(WebsiteService::class), [
                ...$both('name'),
                Field::lookup('category', $this->lookups->own(CategoryWebsiteCMS::class), 'category_website_cms_id'),
                ...$both('description'),
                Field::text('reference_number'),
                Field::choice('status', ['1' => 'active', '0' => 'inactive'], default: '1'),
            ]),
            new Record('website_project_category', Record::routes('website-project-settings'), $own(WebsiteProjectSetting::class), $both('name')),
            new Record('website_project', Record::routes('website-projects'), $own(WebsiteProject::class), [
                ...$both('name'),
                ...$both('title'),
                ...$both('description'),
                Field::lookup('category', $this->lookups->own(WebsiteProjectSetting::class), 'website_project_setting_id'),
                Field::silent('project_details', fn (WebsiteProject $project) => $project->projectDetails()->get()->map(fn (WebsiteProjectDetail $detail) => [
                    'website_service_id' => $detail->website_service_id,
                    'name_ar' => $detail->translations->where('field', 'name')->where('locale', 'ar')->value('content'),
                    'name_en' => $detail->translations->where('field', 'name')->where('locale', 'en')->value('content'),
                ])->all()),
            ]),
            new Record('website_address', Record::routes('website-addresses'), $own(WebsiteAddress::class), [
                ...$both('title'),
                Field::text('address'),
                Field::choice('status', ['1' => 'active', '0' => 'inactive'], default: '1'),
                Field::silent('latitude'),
                Field::silent('longitude'),
            ], title: 'title'),
            new Record('website_social_link', Record::routes('social-media-links'), $own(SocialMediaLink::class), [
                Field::choice('network', array_column(SocialMediaType::cases(), 'value'), 'type'),
                Field::text('link'),
            ], title: fn (SocialMediaLink $link) => trim(__("assistant_records.option.{$link->type?->value}")." {$link->link}")),
            new Record('founder', Record::routes('founders', 'POST', $changeOnly), $own(Founder::class), [
                ...$both('name'), ...$both('job_title'), ...$both('description'),
            ]),
            new Record('website_icon', Record::routes('website-icons', only: $changeOnly), $own(WebsiteIcon::class), [
                ...$both('name'),
                Field::choice('icon_type', ['certificates', 'approvals', 'companies'], 'website_icon_category_type'),
            ]),
            new Record('website_news', Record::routes('website-news', 'POST', $changeOnly), $own(WebsiteNews::class), [
                ...$both('title'),
                ...$both('content'),
                Field::lookup('category', $this->lookups->own(CategoryWebsiteCMS::class), 'category_website_cms_id'),
                Field::date('publish_date'),
                Field::date('end_date'),
            ], title: 'title'),
        ];
    }
}
