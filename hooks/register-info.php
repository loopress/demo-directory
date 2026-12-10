<?php
declare(strict_types=1);

use Loopress\Hooks\Attribute\Action;

/**
 * [register_info key="season"]: one value of the `fell_register` option (options/fell_register.json),
 * the facts the header, footer and about page repeat: season, wardens, noticeboard, emergency.
 */
final class RegisterInfo
{
    #[Action('init')]
    public function registerShortcode(): void
    {
        add_shortcode('register_info', [$this, 'render']);
    }

    public function render(array|string $atts = []): string
    {
        $key = shortcode_atts(['key' => 'season'], $atts)['key'];
        $info = get_option('fell_register', []);

        return is_array($info) && isset($info[$key]) ? esc_html((string) $info[$key]) : '';
    }
}
