<?php

declare(strict_types=1);

use Loopress\Api\Attribute\Permission;

/**
 * GET /wp-json/loopress-api/v1/trails/<slug>: one trail with everything a walker needs, start,
 * stages, summits and the last warden reports. What the trail page (hooks/trail-page.php) shows.
 */
final class TrailDetail
{
    #[Permission(public: true)]
    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $slug = (string) $request->get_param('slug');
        $trail = get_page_by_path(sanitize_title($slug), OBJECT, 'trail');
        if (!$trail instanceof WP_Post || $trail->post_status !== 'publish') {
            return new WP_Error('not_found', 'No trail with that slug.', ['status' => 404]);
        }

        $id = $trail->ID;
        $start = get_field('start', $id) ?: [];
        $difficulty = get_the_terms($id, 'difficulty');
        $features = get_the_terms($id, 'trail_feature');
        $valley = get_the_terms($id, 'valley');

        $response = new WP_REST_Response([
            'id' => $id,
            'slug' => $trail->post_name,
            'name' => get_the_title($trail),
            'link' => get_permalink($trail),
            'summary' => get_the_excerpt($trail),
            'valley' => is_array($valley) ? $valley[0]->name : null,
            'difficulty' => is_array($difficulty) ? ['slug' => $difficulty[0]->slug, 'name' => $difficulty[0]->name] : null,
            'features' => is_array($features) ? wp_list_pluck($features, 'name') : [],
            'distance_km' => (float) get_field('distance_km', $id),
            'ascent_m' => (int) get_field('ascent_m', $id),
            'hours' => [(float) get_field('time_min_h', $id), (float) get_field('time_max_h', $id)],
            'route_type' => (string) get_field('route_type', $id),
            'return_by' => get_field('route_type', $id) === 'linear' ? (string) get_field('return_by', $id) : null,
            'start' => [
                'place' => (string) ($start['place'] ?? ''),
                'grid_ref' => (string) ($start['grid_ref'] ?? ''),
                'postcode' => (string) ($start['postcode'] ?? ''),
                'parking' => !empty($start['parking']) ? (string) ($start['parking_note'] ?? '') : null,
                'bus' => (string) ($start['bus'] ?? ''),
            ],
            'stages' => array_map(fn(array $stage) => [
                'name' => (string) $stage['name'],
                'distance_km' => (float) $stage['distance_km'],
                'note' => (string) $stage['note'],
            ], get_field('stages', $id) ?: []),
            'fells' => array_map(fn(int $fell) => [
                'name' => get_the_title($fell),
                'height_m' => (int) get_field('height_m', $fell),
                'grid_ref' => (string) get_field('grid_ref', $fell),
            ], get_field('fells', $id) ?: []),
            'winter_note' => get_field('winter_caution', $id) ? (string) get_field('winter_note', $id) : null,
            'reports' => array_map(fn(WP_Post $report) => [
                'checked_on' => (string) get_field('checked_on', $report->ID),
                'status' => (string) get_field('status', $report->ID),
                'issue' => get_field('status', $report->ID) !== 'clear' ? (string) get_field('issue', $report->ID) : null,
                'diversion' => get_field('status', $report->ID) === 'closed' ? (string) get_field('diversion', $report->ID) : null,
                'note' => (string) get_field('note', $report->ID),
                'warden' => get_the_author_meta('display_name', (int) $report->post_author),
            ], get_posts([
                'post_type' => 'trail_report',
                'post_status' => 'publish',
                'posts_per_page' => 3,
                'meta_query' => ['trail' => ['key' => 'trail', 'value' => $id], 'date' => ['key' => 'checked_on', 'type' => 'DATE']],
                'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
            ])),
        ]);
        $response->header('Cache-Control', 'public, max-age=300');

        return $response;
    }
}
