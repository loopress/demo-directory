<?php
declare(strict_types=1);

use Loopress\Hooks\Attribute\Filter;

/**
 * Condition reports (cpt/trail_report.json) have their own capabilities (`edit_trail_reports`,
 * `publish_trail_reports`, ...), so a Trail warden (roles/trail-warden.json) can file reports
 * without being able to touch pages or trails. WordPress gives built-in roles none of them:
 * administrators and editors get them all here, on every request, nothing saved in the database.
 */
final class WardenCapabilities
{
    private const CAPABILITIES = [
        'edit_trail_reports', 'edit_others_trail_reports', 'edit_published_trail_reports', 'edit_private_trail_reports',
        'publish_trail_reports', 'read_private_trail_reports',
        'delete_trail_reports', 'delete_others_trail_reports', 'delete_published_trail_reports', 'delete_private_trail_reports',
    ];

    /**
     * @param array<string, bool> $allcaps
     * @return array<string, bool>
     */
    #[Filter('user_has_cap')]
    public function grantToEditors(array $allcaps): array
    {
        if (empty($allcaps['edit_others_posts'])) {
            return $allcaps;
        }

        return array_merge($allcaps, array_fill_keys(self::CAPABILITIES, true));
    }
}
