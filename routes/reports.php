<?php

declare(strict_types=1);

use Loopress\Api\Attribute\Permission;

/**
 * /wp-json/loopress-api/v1/reports
 *   GET   the latest condition reports, newest walk first (`limit`, 20 at most). Public.
 *   POST  a warden files a report from the hillside: trail (slug), status, note, and issue or
 *         diversion when the status asks for them. Needs `publish_trail_reports`, which the
 *         Trail warden role (roles/trail-warden.json) grants.
 */
final class ConditionReports
{
    private const STATUSES = ['clear', 'caution', 'closed'];
    private const ISSUES = ['erosion', 'tree', 'ice', 'flood', 'works'];

    #[Permission(public: true)]
    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $limit = (string) ($request->get_param('limit') ?? '10');
        if (!ctype_digit($limit) || (int) $limit < 1) {
            return new WP_Error('invalid_limit', 'limit must be a whole number, 1 or more.', ['status' => 400]);
        }

        $reports = get_posts([
            'post_type' => 'trail_report',
            'post_status' => 'publish',
            'posts_per_page' => min(20, (int) $limit),
            'meta_query' => ['date' => ['key' => 'checked_on', 'type' => 'DATE']],
            'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
        ]);

        return new WP_REST_Response(array_values(array_filter(array_map([$this, 'format'], $reports))));
    }

    #[Permission(capability: 'publish_trail_reports')]
    public function post(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $trail = get_page_by_path(sanitize_title((string) $request->get_param('trail')), OBJECT, 'trail');
        if (!$trail instanceof WP_Post) {
            return new WP_Error('invalid_trail', 'No trail with that slug.', ['status' => 400]);
        }

        $status = (string) $request->get_param('status');
        if (!in_array($status, self::STATUSES, true)) {
            return new WP_Error('invalid_status', 'status must be one of: ' . implode(', ', self::STATUSES) . '.', ['status' => 400]);
        }

        $issue = (string) $request->get_param('issue');
        if ($status !== 'clear' && !in_array($issue, self::ISSUES, true)) {
            return new WP_Error('invalid_issue', 'issue must be one of: ' . implode(', ', self::ISSUES) . '.', ['status' => 400]);
        }

        $diversion = trim(sanitize_text_field((string) $request->get_param('diversion')));
        if ($status === 'closed' && $diversion === '') {
            return new WP_Error('missing_diversion', 'A closed trail needs a diversion.', ['status' => 400]);
        }

        $note = trim(sanitize_textarea_field((string) $request->get_param('note')));
        if ($note === '') {
            return new WP_Error('missing_note', 'note is required.', ['status' => 400]);
        }

        $today = current_time('Y-m-d');
        $id = wp_insert_post([
            'post_type' => 'trail_report',
            'post_status' => 'publish',
            'post_title' => get_the_title($trail) . ', ' . $today,
            'post_author' => get_current_user_id(),
        ], true);
        if ($id instanceof WP_Error) {
            return $id;
        }

        update_field('trail', $trail->ID, $id);
        update_field('checked_on', str_replace('-', '', $today), $id);
        update_field('status', $status, $id);
        update_field('note', $note, $id);
        if ($status !== 'clear') {
            update_field('issue', $issue, $id);
        }
        if ($status === 'closed') {
            update_field('diversion', $diversion, $id);
        }

        return new WP_REST_Response($this->format(get_post($id)), 201);
    }

    private function format(WP_Post $report): ?array
    {
        $trail = (int) get_field('trail', $report->ID);
        if ($trail === 0 || get_post_status($trail) !== 'publish') {
            return null;
        }

        return [
            'id' => $report->ID,
            'trail' => ['name' => get_the_title($trail), 'link' => get_permalink($trail)],
            'checked_on' => (string) get_field('checked_on', $report->ID),
            'status' => (string) get_field('status', $report->ID),
            'issue' => get_field('status', $report->ID) !== 'clear' ? (string) get_field('issue', $report->ID) : null,
            'diversion' => get_field('status', $report->ID) === 'closed' ? (string) get_field('diversion', $report->ID) : null,
            'note' => (string) get_field('note', $report->ID),
            'warden' => get_the_author_meta('display_name', (int) $report->post_author),
        ];
    }
}
