<?php

declare(strict_types=1);

use Loopress\Api\Attribute\Permission;

/**
 * GET /wp-json/loopress-api/v1/trails: the trail directory, filtered and sorted. The search page
 * (hooks/trail-search.php) renders this same route, so the site and the API never disagree.
 *
 *   q           words in the trail name or summary
 *   valley      a `valley` term slug
 *   difficulty  a `difficulty` term slug: easy, moderate, hard, scramble
 *   feature     a `trail_feature` term slug
 *   max_km      longest distance, in km
 *   sort        distance (default), ascent, grade or name
 *   page, per_page (50 at most)
 */
final class TrailDirectory
{
    private const MAX_PER_PAGE = 50;
    private const SORTS = ['distance', 'ascent', 'grade', 'name'];
    public const GRADES = ['easy' => 1, 'moderate' => 2, 'hard' => 3, 'scramble' => 4];

    #[Permission(public: true)]
    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $page = $this->whole($request->get_param('page'), 1);
        $perPage = $this->whole($request->get_param('per_page'), 20);
        if ($page === null || $page < 1 || $perPage === null || $perPage < 1) {
            return new WP_Error('invalid_page', 'page and per_page must be whole numbers, 1 or more.', ['status' => 400]);
        }

        $sort = (string) ($request->get_param('sort') ?? 'distance');
        if (!in_array($sort, self::SORTS, true)) {
            return new WP_Error('invalid_sort', 'sort must be one of: ' . implode(', ', self::SORTS) . '.', ['status' => 400]);
        }

        $query = [
            'post_type' => 'trail',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'tax_query' => [],
            'meta_query' => [],
        ];

        $words = trim((string) ($request->get_param('q') ?? ''));
        if ($words !== '') {
            $query['s'] = $words;
        }

        foreach (['valley' => 'valley', 'difficulty' => 'difficulty', 'feature' => 'trail_feature'] as $param => $taxonomy) {
            $slug = $request->get_param($param);
            if ($slug === null || $slug === '') {
                continue;
            }
            if (!is_string($slug) || !get_term_by('slug', $slug, $taxonomy) instanceof WP_Term) {
                return new WP_Error("invalid_{$param}", "No {$param} with that slug.", ['status' => 400]);
            }
            $query['tax_query'][] = ['taxonomy' => $taxonomy, 'field' => 'slug', 'terms' => $slug];
        }

        $maxKm = $request->get_param('max_km');
        if ($maxKm !== null && $maxKm !== '') {
            if (!is_numeric($maxKm) || (float) $maxKm <= 0) {
                return new WP_Error('invalid_max_km', 'max_km must be a positive number.', ['status' => 400]);
            }
            $query['meta_query'][] = ['key' => 'distance_km', 'value' => (float) $maxKm, 'compare' => '<=', 'type' => 'DECIMAL(6,1)'];
        }

        $trails = array_map([$this, 'summary'], (new WP_Query($query))->posts);
        usort($trails, $this->comparator($sort));

        $total = count($trails);
        $response = new WP_REST_Response([
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / min(self::MAX_PER_PAGE, $perPage)),
            'trails' => array_slice($trails, ($page - 1) * min(self::MAX_PER_PAGE, $perPage), min(self::MAX_PER_PAGE, $perPage)),
        ]);
        $response->header('Cache-Control', 'public, max-age=300');

        return $response;
    }

    private function summary(int $id): array
    {
        $difficulty = get_the_terms($id, 'difficulty');
        $valley = get_the_terms($id, 'valley');
        $grade = is_array($difficulty) ? $difficulty[0] : null;

        return [
            'id' => $id,
            'slug' => get_post_field('post_name', $id),
            'name' => get_the_title($id),
            'link' => get_permalink($id),
            'summary' => get_the_excerpt($id),
            'valley' => is_array($valley) ? $valley[0]->name : null,
            'difficulty' => $grade ? ['slug' => $grade->slug, 'name' => $grade->name] : null,
            'distance_km' => (float) get_post_meta($id, 'distance_km', true),
            'ascent_m' => (int) get_post_meta($id, 'ascent_m', true),
            'hours' => [(float) get_post_meta($id, 'time_min_h', true), (float) get_post_meta($id, 'time_max_h', true)],
            'route_type' => (string) get_post_meta($id, 'route_type', true),
            'start' => (string) get_post_meta($id, 'start_place', true),
            'status' => $this->status($id),
        ];
    }

    // The latest warden report for the trail: clear, caution or closed, null when never reported.
    private function status(int $id): ?array
    {
        $reports = get_posts([
            'post_type' => 'trail_report',
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'meta_query' => ['trail' => ['key' => 'trail', 'value' => $id], 'date' => ['key' => 'checked_on', 'type' => 'DATE']],
            'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
            'no_found_rows' => true,
        ]);
        if ($reports === []) {
            return null;
        }

        return [
            'status' => (string) get_post_meta($reports[0]->ID, 'status', true),
            'checked_on' => (string) get_post_meta($reports[0]->ID, 'checked_on', true),
        ];
    }

    private function comparator(string $sort): callable
    {
        return match ($sort) {
            'ascent' => fn(array $a, array $b) => [$a['ascent_m'], $a['name']] <=> [$b['ascent_m'], $b['name']],
            'grade' => fn(array $a, array $b) => [self::GRADES[$a['difficulty']['slug'] ?? ''] ?? 9, $a['distance_km']] <=> [self::GRADES[$b['difficulty']['slug'] ?? ''] ?? 9, $b['distance_km']],
            'name' => fn(array $a, array $b) => strcasecmp($a['name'], $b['name']),
            default => fn(array $a, array $b) => [$a['distance_km'], $a['name']] <=> [$b['distance_km'], $b['name']],
        };
    }

    private function whole(mixed $value, int $default): ?int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : (is_int($value) ? $value : null);
    }
}
