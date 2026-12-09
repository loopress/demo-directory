<?php
declare(strict_types=1);

use Loopress\Hooks\Attribute\Action;

/**
 * The directory's shortcodes. Every list is read from the site's own REST routes (routes/), with
 * rest_do_request(), so a page and the public API always show the same thing.
 *
 *   [trail_search]            the search form and its results (pages/trails.html)
 *   [trail_index]             every trail, grouped by valley (pages/home.html)
 *   [condition_board limit=4] the latest warden reports (home, conditions)
 *   [trail_facts part=panel|stages|reports]  one trail, in theme/templates/single-trail.html
 *   [fell_list]               every fell, highest first, with the trails that climb it
 */
final class TrailViews
{
    private const NAMESPACE = '/loopress-api/v1';
    private const STATUS = ['clear' => 'Clear', 'caution' => 'Take care', 'closed' => 'Closed'];
    private const SORTS = ['distance' => 'Shortest first', 'ascent' => 'Least climbing first', 'grade' => 'Easiest first', 'name' => 'A to Z'];

    #[Action('init')]
    public function registerShortcodes(): void
    {
        add_shortcode('trail_search', [$this, 'search']);
        add_shortcode('trail_index', [$this, 'index']);
        add_shortcode('condition_board', [$this, 'board']);
        add_shortcode('trail_facts', [$this, 'facts']);
        add_shortcode('fell_list', [$this, 'fells']);
    }

    public function search(): string
    {
        $params = [];
        foreach (['q', 'valley', 'difficulty', 'feature', 'max_km', 'sort', 'page'] as $key) {
            $value = isset($_GET[$key]) ? sanitize_text_field(wp_unslash((string) $_GET[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public search form
            if ($value !== '') {
                $params[$key] = $value;
            }
        }

        $result = $this->call('/trails', $params + ['per_page' => '20']);
        $form = $this->form($params);
        if ($result instanceof WP_Error) {
            return $form . '<p class="c-empty">' . esc_html($result->get_error_message()) . '</p>';
        }

        $count = sprintf(_n('%d trail', '%d trails', $result['total']), $result['total']);
        $html = $form . '<p class="c-count" role="status"><strong>' . esc_html($count) . '</strong> match' . ($result['total'] === 1 ? 'es' : '') . '</p>';
        if ($result['total'] === 0) {
            return $html . '<p class="c-empty">Nothing in the register matches. Try a longer distance, or any grade.</p>';
        }

        $html .= $this->table($result['trails']);
        if ($result['pages'] > 1) {
            $html .= '<nav class="c-pages" aria-label="Result pages">';
            for ($page = 1; $page <= $result['pages']; $page++) {
                $html .= $page === $result['page']
                    ? '<span aria-current="page">' . $page . '</span>'
                    : '<a href="' . esc_url(add_query_arg(['page' => $page] + $params, get_permalink())) . '">' . $page . '</a>';
            }
            $html .= '</nav>';
        }

        return $html;
    }

    public function index(): string
    {
        $trails = [];
        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            $result = $this->call('/trails', ['sort' => 'grade', 'per_page' => '50', 'page' => (string) $page]);
            if ($result instanceof WP_Error) {
                return '';
            }
            $pages = $result['pages'];
            $trails = array_merge($trails, $result['trails']);
        }

        $html = '';
        foreach (get_terms(['taxonomy' => 'valley', 'hide_empty' => true]) as $valley) {
            $rows = array_values(array_filter($trails, fn(array $trail) => $trail['valley'] === $valley->name));
            if ($rows === []) {
                continue;
            }
            $html .= '<section class="c-valley" id="' . esc_attr($valley->slug) . '">'
                . '<header class="c-valley__head"><h3>' . esc_html($valley->name) . '</h3>'
                . '<p>' . esc_html($valley->description) . '</p></header>'
                . $this->table($rows, false)
                . '</section>';
        }

        return $html;
    }

    public function board(array|string $atts = []): string
    {
        $limit = (string) absint(shortcode_atts(['limit' => 4], $atts)['limit']);
        $reports = $this->call('/reports', ['limit' => $limit]);
        if ($reports instanceof WP_Error || $reports === []) {
            return '<p class="c-empty">No reports filed yet this season.</p>';
        }

        $items = array_map(fn(array $report) => '<li class="c-report c-report--' . esc_attr($report['status']) . '">'
            . '<p class="c-report__meta">' . $this->date($report['checked_on']) . ' ' . $this->status($report['status'], $report['issue']) . '</p>'
            . '<h3 class="c-report__trail"><a href="' . esc_url($report['trail']['link']) . '">' . esc_html($report['trail']['name']) . '</a></h3>'
            . '<p class="c-report__note">' . esc_html($report['note']) . '</p>'
            . ($report['diversion'] ? '<p class="c-report__diversion"><strong>Diversion:</strong> ' . esc_html($report['diversion']) . '</p>' : '')
            . '<p class="c-report__warden">' . esc_html($report['warden']) . '</p>'
            . '</li>', $reports);

        return '<ol class="c-board">' . implode('', $items) . '</ol>';
    }

    public function facts(array|string $atts = []): string
    {
        $part = shortcode_atts(['part' => 'panel'], $atts)['part'];
        $post = get_post();
        if (!$post instanceof WP_Post || $post->post_type !== 'trail') {
            return '';
        }
        $trail = $this->call('/trails/' . $post->post_name);
        if ($trail instanceof WP_Error) {
            return '';
        }

        return match ($part) {
            'stages' => $this->stages($trail),
            'reports' => $this->reports($trail),
            default => $this->panel($trail),
        };
    }

    public function fells(): string
    {
        $fells = get_posts(['post_type' => 'fell', 'posts_per_page' => -1, 'meta_key' => 'height_m', 'orderby' => 'meta_value_num', 'order' => 'DESC']);
        $rows = '';
        foreach ($fells as $fell) {
            $trails = get_posts([
                'post_type' => 'trail',
                'posts_per_page' => -1,
                'meta_query' => [['key' => 'fells', 'value' => '"' . $fell->ID . '"', 'compare' => 'LIKE']],
            ]);
            $links = array_map(fn(WP_Post $trail) => '<a href="' . esc_url(get_permalink($trail)) . '">' . esc_html(get_the_title($trail)) . '</a>', $trails);
            $height = (int) get_field('height_m', $fell->ID);
            $rows .= '<tr>'
                . '<th scope="row">' . esc_html(get_the_title($fell)) . '</th>'
                . '<td class="c-num" data-label="Height"><span class="c-height" style="--h:' . $height . '">' . $height . ' m</span></td>'
                . '<td data-label="Area">' . esc_html((string) get_field('area', $fell->ID)) . '</td>'
                . '<td class="c-mono" data-label="Grid ref">' . esc_html((string) get_field('grid_ref', $fell->ID)) . '</td>'
                . '<td data-label="Climbed on">' . ($links === [] ? '&ndash;' : implode('<br>', $links)) . '</td>'
                . '</tr>';
        }

        return '<table class="c-table c-table--fells"><thead><tr><th scope="col">Fell</th><th scope="col" class="c-num">Height</th><th scope="col">Area</th><th scope="col">Grid ref</th><th scope="col">Climbed on</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    /** The grade, as four bars filled up to its level, then its name. */
    public static function grade(?array $difficulty): string
    {
        if ($difficulty === null) {
            return '';
        }

        return '<span class="c-grade c-grade--' . esc_attr($difficulty['slug']) . '"><span class="c-grade__bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span>' . esc_html($difficulty['name']) . '</span>';
    }

    private function table(array $trails, bool $withValley = true): string
    {
        $rows = array_map(fn(array $trail) => '<tr>'
            . '<td data-label="Grade">' . self::grade($trail['difficulty']) . '</td>'
            . '<th scope="row"><a href="' . esc_url($trail['link']) . '">' . esc_html($trail['name']) . '</a>'
            . '<span class="c-sub">' . esc_html($withValley && $trail['valley'] ? $trail['valley'] . ', from ' . $trail['start'] : 'From ' . $trail['start']) . '</span></th>'
            . '<td class="c-num" data-label="Distance">' . $this->distance($trail['distance_km']) . '</td>'
            . '<td class="c-num" data-label="Ascent">' . number_format_i18n($trail['ascent_m']) . '&#8201;m</td>'
            . '<td class="c-num" data-label="Time">' . $this->hours($trail['hours']) . '</td>'
            . '<td data-label="Last report">' . ($trail['status'] ? $this->status($trail['status']['status']) . '<span class="c-sub">' . $this->date($trail['status']['checked_on']) . '</span>' : '<span class="c-sub">Not walked yet</span>') . '</td>'
            . '</tr>', $trails);

        return '<table class="c-table"><thead><tr>'
            . '<th scope="col">Grade</th><th scope="col">Trail</th><th scope="col" class="c-num">Distance</th><th scope="col" class="c-num">Ascent</th><th scope="col" class="c-num">Time</th><th scope="col">Last report</th>'
            . '</tr></thead><tbody>' . implode('', $rows) . '</tbody></table>';
    }

    private function panel(array $trail): string
    {
        $shape = ['circular' => 'Circular', 'linear' => 'Linear, A to B', 'out-and-back' => 'Out and back'][$trail['route_type']] ?? '';
        $start = $trail['start'];
        $fells = array_map(fn(array $fell) => '<li>' . esc_html($fell['name']) . ' <span class="c-num">' . $fell['height_m'] . '&#8201;m</span></li>', $trail['fells']);

        return '<div class="c-facts">'
            . '<p class="c-facts__grade">' . self::grade($trail['difficulty']) . '</p>'
            . '<dl class="c-facts__numbers">'
            . '<div><dt>Distance</dt><dd>' . number_format_i18n($trail['distance_km'], 1) . '<small>km</small></dd></div>'
            . '<div><dt>Ascent</dt><dd>' . number_format_i18n($trail['ascent_m']) . '<small>m</small></dd></div>'
            . '<div><dt>Time</dt><dd>' . $this->hours($trail['hours'], '<small>h</small>') . '</dd></div>'
            . '</dl>'
            . '<dl class="c-facts__list">'
            . '<dt>Shape</dt><dd>' . esc_html($shape) . '</dd>'
            . ($trail['return_by'] ? '<dt>Getting back</dt><dd>' . esc_html($trail['return_by']) . '</dd>' : '')
            . '<dt>Start</dt><dd>' . esc_html($start['place']) . '<br><span class="c-mono">' . esc_html($start['grid_ref']) . '</span>' . ($start['postcode'] ? ' <span class="c-sub">' . esc_html($start['postcode']) . '</span>' : '') . '</dd>'
            . ($start['parking'] ? '<dt>Parking</dt><dd>' . esc_html($start['parking']) . '</dd>' : '')
            . ($start['bus'] ? '<dt>Bus or boat</dt><dd>' . esc_html($start['bus']) . '</dd>' : '')
            . ($fells ? '<dt>Summits</dt><dd><ul class="c-fells">' . implode('', $fells) . '</ul></dd>' : '')
            . ($trail['features'] ? '<dt>On the way</dt><dd>' . esc_html(implode(', ', $trail['features'])) . '</dd>' : '')
            . '</dl>'
            . ($trail['winter_note'] ? '<p class="c-winter"><strong>In winter</strong> ' . esc_html($trail['winter_note']) . '</p>' : '')
            . '</div>';
    }

    private function stages(array $trail): string
    {
        $done = 0.0;
        $rows = '';
        foreach ($trail['stages'] as $number => $stage) {
            $done += $stage['distance_km'];
            $rows .= '<li class="c-stage"><span class="c-stage__km">' . number_format_i18n($done, 1) . '&#8201;km</span>'
                . '<h3>' . ($number + 1) . '. ' . esc_html($stage['name']) . '</h3>'
                . '<p>' . esc_html($stage['note']) . '</p></li>';
        }

        return '<h2 class="c-section-title">The route, stage by stage</h2><ol class="c-stages">' . $rows . '</ol>';
    }

    private function reports(array $trail): string
    {
        $html = '<h2 class="c-section-title">Warden reports</h2>';
        if ($trail['reports'] === []) {
            return $html . '<p class="c-empty">No warden has reported on this trail yet this season.</p>';
        }

        $items = array_map(fn(array $report) => '<li class="c-report c-report--' . esc_attr($report['status']) . '">'
            . '<p class="c-report__meta">' . $this->date($report['checked_on']) . ' ' . $this->status($report['status'], $report['issue']) . '</p>'
            . '<p class="c-report__note">' . esc_html($report['note']) . '</p>'
            . ($report['diversion'] ? '<p class="c-report__diversion"><strong>Diversion:</strong> ' . esc_html($report['diversion']) . '</p>' : '')
            . '<p class="c-report__warden">' . esc_html($report['warden']) . '</p></li>', $trail['reports']);

        return $html . '<ol class="c-board c-board--trail">' . implode('', $items) . '</ol>';
    }

    private function form(array $params): string
    {
        $select = function (string $name, string $label, array $options) use ($params): string {
            $html = '<label class="c-field"><span>' . esc_html($label) . '</span><select name="' . esc_attr($name) . '">';
            foreach ($options as $value => $text) {
                $html .= '<option value="' . esc_attr((string) $value) . '"' . selected($params[$name] ?? '', (string) $value, false) . '>' . esc_html($text) . '</option>';
            }

            return $html . '</select></label>';
        };
        $terms = fn(string $taxonomy, string $any) => ['' => $any] + wp_list_pluck(get_terms(['taxonomy' => $taxonomy, 'hide_empty' => true, 'orderby' => 'term_id']), 'name', 'slug');

        return '<form class="c-search" role="search" method="get" action="' . esc_url(get_permalink()) . '">'
            . '<label class="c-field c-field--wide"><span>Name or place</span><input type="search" name="q" value="' . esc_attr($params['q'] ?? '') . '" placeholder="Helvellyn, Grasmere, tarn"></label>'
            . $select('valley', 'Valley', $terms('valley', 'Any valley'))
            . $select('difficulty', 'Grade', $terms('difficulty', 'Any grade'))
            . $select('feature', 'On the way', $terms('trail_feature', 'Anything'))
            . $select('max_km', 'Distance', ['' => 'Any length', '5' => 'Up to 5 km', '8' => 'Up to 8 km', '12' => 'Up to 12 km'])
            . $select('sort', 'Order', self::SORTS)
            . '<button type="submit" class="c-button">Find walks</button>'
            . '</form>';
    }

    private function distance(float $km): string
    {
        return '<span class="c-km" style="--km:' . esc_attr((string) $km) . '">' . number_format_i18n($km, 1) . '&#8201;km</span>';
    }

    private function hours(array $hours, string $unit = '&#8201;h'): string
    {
        [$min, $max] = array_map(fn(float $h) => rtrim(rtrim(number_format($h, 1), '0'), '.'), $hours);

        return $min === $max ? $min . $unit : $min . '&ndash;' . $max . $unit;
    }

    private function status(string $status, ?string $issue = null): string
    {
        return '<span class="c-status c-status--' . esc_attr($status) . '">' . esc_html(self::STATUS[$status] ?? $status)
            . ($issue ? '<span class="c-status__issue">, ' . esc_html(strtolower($issue)) . '</span>' : '') . '</span>';
    }

    private function date(string $date): string
    {
        $time = strtotime($date);

        return $time ? '<time datetime="' . esc_attr(gmdate('Y-m-d', $time)) . '">' . esc_html(gmdate('j M', $time)) . '</time>' : '';
    }

    /** @return array<mixed>|WP_Error */
    private function call(string $path, array $params = []): array|WP_Error
    {
        $request = new WP_REST_Request('GET', self::NAMESPACE . $path);
        $request->set_query_params($params);
        $response = rest_do_request($request);
        if ($response->is_error()) {
            return $response->as_error();
        }

        return (array) $response->get_data();
    }
}
