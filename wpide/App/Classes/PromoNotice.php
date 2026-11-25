<?php
namespace WPIDE\App\Classes;

use Exception;
use const WPIDE\Constants\AUTHOR_URL;
use const WPIDE\Constants\PLUGIN_URL;
use const WPIDE\Constants\NAME;
use const WPIDE\Constants\SLUG;
use const WPIDE\Constants\VERSION;
use const WPIDE\Constants\ASSETS_URL;

use DateTime;
use DateInterval;
use WPIDE\App\App;

/**
 * Class that takes care of adding promo notice if available based on current date
 */

class PromoNotice {

    /**
     * Dismissed option key
     */
    public static $dismissed_option = '';

    /**
     * Today date
     */
    public static $today = null;

    /**
     * @throws Exception
     */
    public static function init() {

        if(!empty(self::$today)) {
            return;
        }

        self::$dismissed_option = App::instance()->prefix('promos_dismissed');
        self::$today = new DateTime();

        // Add Ajax Events
        add_action("wp_ajax_".SLUG."_promo_dismiss_action", [__CLASS__, 'ajaxPromoDismissAction']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueueAdminAssets'], 1);

        if(!self::enabled()) {
            return;
        }

        // Init Promo Notice
        add_action( 'admin_notices', [ __CLASS__, 'addPromoNotice' ] );

    }

    /**
     * @throws Exception
     */
    public static function enabled(): bool
    {

        if(!Freemius::showSubmenus()) {
            return false;
        }

        try {
            $promo = self::getActivePromo();
            return $promo && !self::isPromoDismissed($promo->id);
        }catch (Exception $error) {
            return false;
        }
    }

    /**
     * @throws Exception
     */
    public static function getPromos(): array
    {

        $year = self::$today->format('Y');

        return array_map(function ($promo) {

            $promo['id'] = md5($promo['name'] . $promo['start'] . $promo['end']);
            $promo['start'] = new DateTime($promo['start']);
            //end date end of day
            $promo['end'] = (new DateTime($promo['end']))->add(new DateInterval('P1D'))->sub(new DateInterval('PT1S'));

            return (object)$promo;
        }, [
                [
                        "name" => "Valentine's Day Sale",
                        "discount" => "15%",
                        "coupon" => "VALENTINE",
                        "start" => "14-02-" . $year,
                        "end" => "14-02-" . $year
                ],
                [
                        "name" => "Mother’s Day Sale",
                        "discount" => "15%",
                        "coupon" => "MOTHERS",
                        "start" => "second Sunday of May " . $year,
                        "end" => "second Sunday of May " . $year
                ],
                [
                        "name" => "Father’s Day Sale",
                        "discount" => "15%",
                        "coupon" => "FATHERS",
                        "start" => "third Sunday of June " . $year,
                        "end" => "third Sunday of June " . $year
                ],
                [
                        "name" => "Halloween Sale",
                        "discount" => "15%",
                        "coupon" => "HALLOWEEN",
                        "start" => "28-10-" . $year,
                        "end" => "31-10-" . $year
                ],
                [
                        "name" => "Black Friday + Cyber Monday Sale",
                        "discount" => "40%",
                        "coupon" => "BFCM",
                        "start" => "24-11-" . $year,
                        "end" => "01-12-" . $year
                ],
                [
                        "name" => "Christmas Sale",
                        "discount" => "25%",
                        "coupon" => "XMAS",
                        "start" => "24-12-" . $year,
                        "end" => "27-12-" . $year
                ]
        ]);
    }

    /**
     * @throws Exception
     */
    public static function getPromoById($id): ?object
    {

        $promos = self::getPromos();

        $results = array_filter($promos, function($promo) use($id) {
            return $promo->id === $id;
        });

        return !empty($results) ? array_shift($results) : null;
    }

    /**
     * @throws Exception
     */
    public static function promoExists($id): bool
    {
        return !empty(self::getPromoById($id));
    }

    /**
     * @throws Exception
     */
    public static function getActivePromo(): ?object
    {

        $promos = self::getPromos();

        foreach($promos as $promo) {

            if(self::$today >= $promo->start && self::$today <= $promo->end) {

                return $promo;
            }
        }

        return null;
    }

    public static function getDismissedPromos(): array
    {

        $dismissed = get_option(self::$dismissed_option);

        return is_array($dismissed) ? $dismissed : [];
    }

    /**
     * @throws Exception
     */
    public static function cleanDismissedPromos($dismissed)
    {
        foreach($dismissed as $key => $id) {
            if(!self::promoExists($id)) {
                unset($dismissed[$key]);
            }
        }

        return $dismissed;
    }

    /**
     * @throws Exception
     */
    public static function dismissPromo($id): bool
    {

        $dismissed = self::getDismissedPromos();

        if(!in_array($id, $dismissed)) {
            $dismissed = self::cleanDismissedPromos($dismissed);
            $dismissed[] = $id;
            return update_option(self::$dismissed_option, $dismissed);
        }

        return true;
    }

    public static function isPromoDismissed($id): bool
    {
        $dismissed = self::getDismissedPromos();

        return in_array($id, $dismissed);
    }

    public static function ajaxPromoDismissAction() {

        // Continue only if the nonce is correct
        $nonce = isset($_REQUEST['_nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_nonce'])) : '';

        if ( ! wp_verify_nonce( $nonce, App::instance()->prefix('promo_dismiss_nonce') ) ) {
            wp_send_json_error();
        }

        $id = isset($_POST['params']['id']) ? sanitize_text_field(wp_unslash($_POST['params']['id'])) : '';

        $dismissed = self::dismissPromo($id);

        if($dismissed) {
            wp_send_json_success();
        }else {
            wp_send_json_error();
        }
    }

    /**
     * @throws Exception
     */
    public static function addPromoNotice() {

        $current_user = wp_get_current_user();
        $first_name = ucfirst(strtolower(!empty($current_user->user_firstname) ? $current_user->user_firstname : $current_user->display_name));

        $promo = self::getActivePromo();
        $startYear = $promo->start->format('Y');
        $endYear = $promo->end->format('Y');

        $promoDays = $promo->end->diff($promo->start)->days;

        if($promoDays === 0) {

            $endDate = esc_html__('the end of the day', 'wpide');

        }else if($promoDays === 1) {

            $endDate = esc_html__('tomorrow', 'wpide');

        }else{

            $endDateFormat = 'M jS';

            if($startYear !== $endYear) {
                $endDateFormat .= ', Y';
            }
            $endDate = $promo->end->format($endDateFormat);
        }

        $action = SLUG."_promo_dismiss_action";

        $params = [
            'id' => $promo->id
        ];

        $dataParams = wp_json_encode($params);

        ?>
        <div class="notice notice-info wpide-notice" data-slug="<?php echo esc_attr(SLUG); ?>">
            <p><?php
                /* translators: 1: user first name, 2: promotion name, 3: promotion end date */
                echo wp_kses(sprintf(esc_html__('Hey %1$s, %2$s is LIVE until %3$s!', "wpide"), esc_html($first_name), '<strong>' . esc_html($promo->name) . '</strong>', '<strong>' . esc_html($endDate) . '</strong>'), ['strong' => []]); ?>
            <p><?php
                /* translators: 1: discount amount, 2: plugin name, 3: coupon code */
                echo wp_kses(sprintf(esc_html__('Get %1$s OFF on a %2$s license using this coupon: %3$s', "wpide"), '<strong>' . esc_html($promo->discount) . '</strong>', '<strong>' . esc_html(NAME) . '</strong>', '<strong>' . esc_html($promo->coupon) . '</strong>'), ['strong' => []]); ?></p>
            <ul class="wpide-notice-action" data-action="<?php echo esc_attr($action);?>" data-nonce="<?php echo esc_attr(wp_create_nonce( App::instance()->prefix('promo_dismiss_nonce') )) ?>">
                <?php
                // The in-admin pricing page only exists where Freemius shows WPIDE's submenus (not on a
                // multisite sub-site of a network-activated install, nor before opt-in); elsewhere the
                // upgrade goes to the pricing page on wpide.com, where the coupon applies at checkout.
                $upgrade_in_admin = Freemius::showUpgradeLink() && self::adminPageRegistered(SLUG . '-pricing');
                $upgrade_url      = $upgrade_in_admin ? Freemius::sdk()->get_upgrade_url() : App::instance()->getExternalUrl('promo-notice', PLUGIN_URL . '/pricing/');
                ?>
                <li><span class="dashicons dashicons-thumbs-up"></span> <a href="<?php echo esc_url($upgrade_url);?>"<?php echo $upgrade_in_admin ? '' : ' target="_blank" rel="noopener"'; ?>><?php echo esc_html__( 'Upgrade', 'wpide' ) ?></a></li>
                <li><span class="dashicons dashicons-products"></span> <a target="_blank" href="<?php echo esc_url(App::instance()->getExternalUrl('promo-notice', AUTHOR_URL.'/plugins'));?>"><?php echo esc_html__( 'More Products', 'wpide' ) ?></a></li>
                <li><span class="dashicons dashicons-dismiss"></span> <a data-action="dismiss" data-params="<?php echo esc_attr($dataParams);?>" href="#"><?php echo esc_html__( 'Dismiss', 'wpide' ) ?></a></li>
            </ul>
        </div>
        <?php
    }

    public static function enqueueAdminAssets()
    {

        wp_enqueue_script(SLUG.'-notice', ASSETS_URL.'global/js/notice-min.js', [], VERSION);
        wp_enqueue_style(SLUG.'-notice', ASSETS_URL.'global/css/notice.css', [], VERSION);
    }


    /**
     * Whether WordPress registered an admin page on this screen's menu (network or site), so a
     * link to it opens instead of "Sorry, you are not allowed to access this page".
     */
    private static function adminPageRegistered(string $page): bool
    {
        global $_registered_pages;

        foreach (array_keys((array) $_registered_pages) as $hook) {
            if (substr($hook, -strlen('_page_' . $page)) === '_page_' . $page) {
                return true;
            }
        }

        return false;
    }
}
