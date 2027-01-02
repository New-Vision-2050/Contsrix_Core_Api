<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\RoleAndPermission\Access\AccessRefusals;

/**
 * Who was refused, or would have been while the checks are off: see AccessRefusals.
 */
class PermissionsRefusalsCommand extends Command
{
    protected $signature = 'permissions:refusals
        {--days=7 : How far back to look}
        {--seal= : Print the addresses for one reader only. A public key of sodium_crypto_box_keypair(), in base64}';

    protected $description = 'Count the people that the API access checks refused, or would refuse once they are on. Reads only, prints counts only';

    public function handle(): int
    {
        $lines = DB::table('api_access_refusals')->where('day', '>=', now()->subDays((int) $this->option('days'))->toDateString());

        foreach ([0 => 'would be refused', 1 => 'were refused'] as $blocked => $words) {
            $these = (clone $lines)->where('blocked', $blocked)->where('kind', '!=', AccessRefusals::SHORT);
            $this->line(sprintf(
                '%d people in %d companies %s, on %d addresses',
                (clone $these)->where('user_id', '!=', '')->distinct()->count('user_id'),
                (clone $these)->where('company_id', '!=', '')->distinct()->count('company_id'),
                $words,
                (clone $these)->distinct()->count('route'),
            ));
        }

        $shorter = (clone $lines)->where('kind', AccessRefusals::SHORT);
        $this->line(sprintf('%d people would get a shorter answer, on %d addresses',
            (clone $shorter)->distinct()->count('user_id'), (clone $shorter)->distinct()->count('route')));

        $rows = $lines->groupBy('route', 'kind', 'blocked', 'program')->orderBy('route')
            ->get(['route', 'kind', 'blocked', 'program', DB::raw('count(distinct user_id) as people'), DB::raw('sum(hits) as requests')])
            ->map(fn (object $row) => array_values((array) $row))->all();
        $seal = (string) $this->option('seal');

        if ($seal === '') {
            $this->table(['address', 'check', 'refused', 'program', 'people', 'requests'], $rows);

            return self::SUCCESS;
        }

        $key = base64_decode($seal, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            $this->error('This is not a public key.');

            return self::FAILURE;
        }
        $this->line('sealed: '.base64_encode(sodium_crypto_box_seal((string) gzencode(json_encode($rows, JSON_THROW_ON_ERROR)), $key)));

        return self::SUCCESS;
    }
}
