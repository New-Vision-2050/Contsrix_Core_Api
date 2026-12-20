<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\CustomException;
use Closure;
use Illuminate\Http\Request;
use App\Support\TenantLookupCache;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\WebsiteCMS\WebsiteTheme\Models\WebsiteTheme;
use Symfony\Component\HttpFoundation\Response;

class DomainToTenantMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next): mixed
    {
        // Get the X-Domain header
        $domainName = $request->header('X-Domain');

        // If X-Domain header is present
        if ($domainName) {
            // Cached (Redis) to avoid 1-2 database queries on every request. Invalidated when a
            // Domain or WebsiteTheme changes (AppServiceProvider::registerTenantLookupInvalidation).
            $companyId = TenantLookupCache::companyIdForDomain($domainName, function () use ($domainName) {
                $companyId = Domain::where('domain', $domainName)->value('company_id');
                if (!$companyId) {
                    $companyId = WebsiteTheme::withoutEagerLoads()->where('url', $domainName)->value('company_id');
                }
                return $companyId ? (string) $companyId : null;
            });
            // If domain exists, set the X-Tenant header with the company_id
            if ($companyId) {
                $request->headers->set('X-Tenant', (string)$companyId);
                if (empty($request->get('company_id')) && $request->method() != 'GET') {
                    $request->merge(['company_id' => (string)$companyId]);
                }
            }
        }

        return $next($request);
    }
}
