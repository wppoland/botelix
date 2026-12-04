<?php

declare(strict_types=1);

namespace Botelix\Admin;

use Botelix\Contract\HasHooks;
use Botelix\Model\Scheme;
use Botelix\Service\DepositService;
use Botelix\Service\SchemeResolver;

defined('ABSPATH') || exit;

/**
 * Settings admin interface for Botelix DRS.
 */
final class SettingsPage implements HasHooks
{
    public const PAGE_SLUG = 'botelix-settings';

    public function __construct(private DepositService $depositService)
    {
    }

    public function registerHooks(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_filter('plugin_action_links_' . plugin_basename(\Botelix\PLUGIN_FILE), [$this, 'actionLinks']);
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_init', [$this, 'addPrivacyPolicyContent']);
        // options.php checks manage_options unless the group says otherwise.
        add_filter('option_page_capability_' . self::PAGE_SLUG, static fn (): string => 'manage_woocommerce');
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public function actionLinks(array $links): array
    {
        array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)), esc_html__('Deposit Return (DRS)', 'botelix')));

        return $links;
    }

    public function registerMenu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('Botelix Deposit Return', 'botelix'),
            __('Deposit Return (DRS)', 'botelix'),
            'manage_woocommerce',
            self::PAGE_SLUG,
            [$this, 'renderPage']
        );
    }

    public function registerSettings(): void
    {
        register_setting(self::PAGE_SLUG, DepositService::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitizeSettings'],
            'default' => DepositService::DEFAULTS,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sanitizeSettings(array $input): array
    {
        $sanitized = [];

        $sanitized['enabled'] = ! empty($input['enabled']) ? '1' : '0';
        $scheme = sanitize_key((string) ($input['default_scheme'] ?? Scheme::SCHEME_PL));
        $sanitized['default_scheme'] = Scheme::get($scheme) !== null ? $scheme : Scheme::SCHEME_PL;
        $sanitized['enable_destination_matching'] = ! empty($input['enable_destination_matching']) ? '1' : '0';
        $sanitized['exempt_unsupported_exports'] = ! empty($input['exempt_unsupported_exports']) ? '1' : '0';

        foreach (Scheme::all() as $schemeId => $scheme) {
            $labelKey = 'fee_label_' . $schemeId;
            if (isset($input[$labelKey])) {
                $sanitized[$labelKey] = sanitize_text_field((string) $input[$labelKey]);
            }

            $noticeKey = 'product_notice_' . $schemeId;
            if (isset($input[$noticeKey])) {
                $sanitized[$noticeKey] = sanitize_text_field((string) $input[$noticeKey]);
            }

            foreach (array_keys(array_filter((array) $scheme['rates'])) as $category) {
                $amountKey = 'amount_' . $schemeId . '_' . $category;
                if (isset($input[$amountKey]) && $input[$amountKey] !== '') {
                    $sanitized[$amountKey] = max(0.0, (float) $input[$amountKey]);
                }
            }
        }

        return $sanitized;
    }

    public function renderPage(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $raw      = get_option(DepositService::OPTION, []);
        $settings = array_merge(DepositService::DEFAULTS, is_array($raw) ? $raw : []);
        ?>
        <div class="wrap botelix-settings-wrap">
            <h1><?php echo esc_html__('Botelix - Multi-Country Deposit Return Scheme (DRS)', 'botelix'); ?></h1>
            <p class="description">
                <?php echo esc_html__('Configure statutory container deposit schemes for European ecommerce.', 'botelix'); ?>
            </p>

            <?php
            $unchargeable = $this->depositService->isEnabled() ? $this->depositService->unchargeableSchemes() : [];
            if ($unchargeable !== []) :
                ?>
                <div class="notice notice-warning inline">
                    <p><?php
                        echo esc_html(sprintf(
                            /* translators: %s: store currency code, e.g. PLN */
                            __('These schemes charge nothing in this store. Their rates are set in law in their own currency, the store sells in %s, and Botelix does not convert currencies:', 'botelix'),
                            $this->depositService->storeCurrency()
                        ));
                    ?></p>
                    <ul style="list-style:disc; padding-left:20px;">
                        <?php foreach ($unchargeable as $schemeId => $currency) : ?>
                            <li><?php
                                echo esc_html(sprintf(
                                    /* translators: 1: scheme name, 2: scheme currency code, e.g. EUR */
                                    __('%1$s (rates in %2$s)', 'botelix'),
                                    (string) (Scheme::get($schemeId)['name'] ?? $schemeId),
                                    $currency
                                ));
                            ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php
                settings_fields(self::PAGE_SLUG);
                ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php echo esc_html__('Enable Deposit Scheme', 'botelix'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(DepositService::OPTION); ?>[enabled]" value="1" <?php checked(! empty($settings['enabled'])); ?> />
                                <?php echo esc_html__('Activate container deposit calculation and notices', 'botelix'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Default Scheme', 'botelix'); ?></th>
                        <td>
                            <select name="<?php echo esc_attr(DepositService::OPTION); ?>[default_scheme]">
                                <?php foreach (Scheme::all() as $id => $scheme) : ?>
                                    <option value="<?php echo esc_attr($id); ?>" <?php selected(($settings['default_scheme'] ?? Scheme::SCHEME_PL), $id); ?>>
                                        <?php echo esc_html($scheme['name'] . ' (' . $scheme['law'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php echo esc_html__('Default statutory scheme applied when destination matching is off or country is domestic.', 'botelix'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Cross-Border Destination Matching', 'botelix'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(DepositService::OPTION); ?>[enable_destination_matching]" value="1" <?php checked(! empty($settings['enable_destination_matching'])); ?> />
                                <?php
                                echo esc_html(sprintf(
                                    /* translators: %s: comma-separated country codes, e.g. PL, RO, AT */
                                    __('Automatically apply the destination country scheme (%s) based on shipping address', 'botelix'),
                                    implode(', ', array_keys(SchemeResolver::COUNTRY_MAP))
                                ));
                                ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Export Exemption', 'botelix'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(DepositService::OPTION); ?>[exempt_unsupported_exports]" value="1" <?php checked(! empty($settings['exempt_unsupported_exports'])); ?> />
                                <?php echo esc_html__('Do not charge container deposits when shipping outside covered deposit jurisdictions', 'botelix'); ?>
                            </label>
                        </td>
                    </tr>
                </table>

                <h2><?php echo esc_html__('Statutory Schemes & Default Amounts', 'botelix'); ?></h2>
                <div class="botelix-schemes-accordion">
                    <?php foreach (Scheme::all() as $schemeId => $scheme) : ?>
                        <div class="botelix-scheme-card" style="background:#fff; border:1px solid #ccd0d4; padding:15px; margin-bottom:15px; border-radius:4px;">
                            <h3><?php echo esc_html($scheme['name']); ?></h3>
                            <p><strong><?php echo esc_html__('Legal basis:', 'botelix'); ?></strong> <code><?php echo esc_html($scheme['law']); ?></code></p>
                            <p><strong><?php echo esc_html__('Tax status:', 'botelix'); ?></strong> <?php
                            if ($this->depositService->isTaxable($schemeId)) {
                                echo esc_html__('Amount includes VAT: the fee is the net share and WooCommerce adds the tax back', 'botelix');
                            } elseif (apply_filters('botelix_scheme_taxable', (bool) $scheme['taxable'], $schemeId)) {
                                echo esc_html__('Amount includes VAT, but WooCommerce taxes are off, so the full amount is added without tax', 'botelix');
                            } else {
                                echo esc_html__('Non-taxable fee (outside VAT base)', 'botelix');
                            }
                            ?></p>

                            <table class="form-table" style="margin-top:0;">
                                <tr>
                                    <th scope="row"><?php echo esc_html__('Fee Label', 'botelix'); ?></th>
                                    <td>
                                        <input type="text" class="regular-text" name="<?php echo esc_attr(DepositService::OPTION); ?>[fee_label_<?php echo esc_attr($schemeId); ?>]" value="<?php echo esc_attr($settings['fee_label_' . $schemeId] ?? ''); ?>" placeholder="<?php echo esc_attr($scheme['default_label']); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><?php echo esc_html__('Product Notice Template', 'botelix'); ?></th>
                                    <td>
                                        <input type="text" class="large-text" name="<?php echo esc_attr(DepositService::OPTION); ?>[product_notice_<?php echo esc_attr($schemeId); ?>]" value="<?php echo esc_attr($settings['product_notice_' . $schemeId] ?? ''); ?>" placeholder="<?php echo esc_attr($scheme['default_notice']); ?>" />
                                        <p class="description"><?php
                                            /* translators: %s is shown literally: a placeholder token merchants may type */
                                            echo esc_html__('Leave empty for the default text shown in the field. Use {amount} or %s where the formatted deposit amount goes.', 'botelix');
                                        ?></p>
                                    </td>
                                </tr>
                                <?php $rates = array_filter((array) $scheme['rates']); ?>
                                <?php if ($rates !== []) : ?>
                                    <tr>
                                        <th scope="row"><?php echo esc_html__('Statutory Rates', 'botelix'); ?></th>
                                        <td>
                                            <?php foreach ($rates as $category => $rate) :
                                                $amountVal = $settings['amount_' . $schemeId . '_' . $category] ?? $rate['amount'];
                                                ?>
                                                <div style="margin-bottom:8px;">
                                                    <label style="display:inline-block; min-width:320px;">
                                                        <?php echo esc_html($rate['label']); ?>:
                                                    </label>
                                                    <input type="number" step="0.01" min="0" style="width:100px;" name="<?php echo esc_attr(DepositService::OPTION); ?>[amount_<?php echo esc_attr($schemeId . '_' . $category); ?>]" value="<?php echo esc_attr((string) $amountVal); ?>" />
                                                    <span><?php echo esc_html($scheme['currency'] !== '' ? $scheme['currency'] : $this->depositService->storeCurrency()); ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </table>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php submit_button(); ?>
            </form>
            <?php $this->renderCompanionCard(); ?>
        </div>
        <?php
    }

    /**
     * Cross-recommendation card for sister plugins (Shoplex EU Compliance).
     * Strictly scoped to the Botelix settings screen per WordPress.org Guideline 11.
     */
    private function renderCompanionCard(): void
    {
        $isShoplexActive = defined('\\Shoplex\\VERSION') || (function_exists('is_plugin_active') && (is_plugin_active('shoplex/shoplex.php') || is_plugin_active('plogins-shoplex/shoplex.php')));

        ?>
        <div class="card" style="max-width: 800px; margin-top: 24px; padding: 18px 22px;">
            <h2 class="title" style="margin-top: 0; font-size: 15px;"><?php echo esc_html__('Complementary integration: Shoplex - EU Compliance for WooCommerce', 'botelix'); ?></h2>
            <p style="color: #50575e; line-height: 1.5;">
                <?php echo esc_html__('Pair Botelix deposit return automation with Shoplex for complete EU storewide compliance, including Omnibus price tracking, food nutrition disclosures, and statutory consumer notices.', 'botelix'); ?>
            </p>
            <?php if ($isShoplexActive) : ?>
                <p style="color: #007017; font-weight: 600; margin-bottom: 0;">
                    <span class="dashicons dashicons-yes-alt" style="vertical-align: text-bottom;"></span>
                    <?php echo esc_html__('Shoplex is active.', 'botelix'); ?>
                </p>
            <?php else : ?>
                <p style="margin-bottom: 0;">
                    <a href="<?php echo esc_url(admin_url('plugin-install.php?s=' . rawurlencode('Shoplex - EU Compliance for WooCommerce') . '&tab=search&type=term')); ?>" class="button button-secondary">
                        <?php echo esc_html__('Explore Shoplex EU Compliance', 'botelix'); ?> &rarr;
                    </a>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Adds a pointer to the plugin's privacy notice to the Privacy Policy guide.
     */
    public function addPrivacyPolicyContent(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            'Botelix - Deposit Return Scheme (Pfand, SGR, Kaucja, Zaloh)',
            wp_kses_post(wpautop(sprintf(
                /* translators: %s: link to the privacy notice */
                __('What this plugin stores and sends is described at %s.', 'botelix'),
                '<a href="https://plogins.com/botelix/privacy/">plogins.com/botelix/privacy/</a>',
            ))),
        );
    }
}
