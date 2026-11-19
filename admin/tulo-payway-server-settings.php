<?php

/**
 * Provide a admin area view for the plugin
 *
 * This file is used to markup the admin-facing aspects of the plugin.
 *
 * @link       http://adeprimo.se
 * @since      1.0.0
 *
 * @package    Tulo_Payway_Server
 * @subpackage Tulo_Payway_Server/admin/partials
 */

//Get the active tab from the $_GET param
$default_tab = null;
$tab = isset($_GET['tab']) ? $_GET['tab'] : $default_tab;



if(isset($_POST['action']) && $_POST['action'] == 'update')
{
    // Reject forged or expired submissions before saving anything (dies with WordPress' "link expired" page).
    check_admin_referer('tulo_payway_settings');
    update_option('tulo_plugin_active', isset($_POST["tulo_plugin_active"]) ? "on" : "");
    update_option('tulo_debug_log_active', isset($_POST["tulo_debug_log_active"]) ? "on" : "");
    update_option('tulo_article_purchase_enabled', isset($_POST["tulo_article_purchase_enabled"]) ? "on" : "");
    update_option('tulo_session_restricted_only', isset($_POST["tulo_session_restricted_only"]) ? "on" : "");
    update_option("tulo_session_refresh_timeout", $_POST["tulo_session_refresh_timeout"]);
    update_option("tulo_authentication_url", $_POST["tulo_authentication_url"]);
    update_option("tulo_server_client_id", $_POST["tulo_server_client_id"]);
    update_option("tulo_server_secret", $_POST["tulo_server_secret"]);
    update_option("tulo_organisation_id", $_POST["tulo_organisation_id"]);
    update_option("tulo_cookie_domain", $_POST["tulo_cookie_domain"]);
    update_option("tulo_environment", $_POST["tulo_environment"]);
    update_option('tulo_whitelist_ip', $_POST["tulo_whitelist_ip"]);
    update_option('tulo_trusted_proxies', sanitize_textarea_field(stripslashes($_POST["tulo_trusted_proxies"] ?? "")));
    update_option('tulo_except_header_name', $_POST["tulo_except_header_name"]);
    update_option('tulo_except_header_value', $_POST["tulo_except_header_value"]);
    $bot_user_agents = Tulo_Payway_API_SSO2::split_lines(sanitize_textarea_field(stripslashes($_POST["tulo_bot_user_agents"] ?? "")));
    if ($bot_user_agents === Tulo_Payway_API_SSO2::DEFAULT_BOT_USER_AGENTS) {
        // Do not store an unchanged default list, so that future changes to the defaults apply.
        delete_option('tulo_bot_user_agents');
    } else {
        // An empty value disables bot detection.
        update_option('tulo_bot_user_agents', implode("\n", $bot_user_agents));
    }
    update_option('tulo_expose_account_id', isset($_POST["tulo_expose_account_id"]) ? "on" : "");
    update_option('tulo_expose_email', isset($_POST["tulo_expose_email"]) ? "on" : "");
    update_option('tulo_expose_customer_number', isset($_POST["tulo_expose_customer_number"]) ? "on" : "");
    foreach(Tulo_Payway_Server_Admin::get_post_types() as $posttype)
    {
        $key = 'tulo_'.$posttype['name'].'_default_restricted';
        if (isset($_POST[$key]))
            update_option($key, $_POST[$key]);
    }
    update_option("tulo_permission_required_loggedin", stripslashes($_POST["tulo_permission_required_loggedin"]));
    update_option("tulo_permission_required_not_loggedin", stripslashes($_POST["tulo_permission_required_not_loggedin"]));
    $products = json_decode(stripslashes($_POST["tulo_products_val"]));
    update_option("tulo_products", $products);
}

function tulo_server_render_text_option_setting($label, $name, $helper = null)
{
    $value = get_option($name);
    if (empty($value) && $name == "tulo_session_refresh_timeout") 
        $value = 360;
    ?>

    <tr>
	    <th scope="row">
                <label for="<?php echo $name ?>">
                    <?php echo esc_html( $label ); ?>
                    <?php if ($name == "tulo_session_refresh_timeout") { ?>
                        <br/><i>
                            <?php _e('At least 360 seconds in production', 'tulo'); ?></i>                    
                        </i>
                    <?php } ?>
                    <?php if ($name == "tulo_authentication_url") { ?>
                        <br/><i>
                            <?php _e("Leave empty if this site is providing it's login-form", 'tulo'); ?></i>                    
                        </i>
                    <?php } ?>
                </label>
        </th>
        <td>
            <input class="regular-text " type="text" name="<?php echo $name ?>" id="<?php echo $name ?>" value="<?php echo esc_attr( $value ) ?>" />
            <?php if($helper != null){
                      echo $helper;
                  } ?>
        </td>
    </tr>
<?php }

function tulo_server_render_landing($label, $name)
{
    //$value = get_option($name);
    ?>

    <tr>
	    <th scope="row">
                <label for="<?php echo $name ?>">
                    <?php echo esc_html( $label ); ?>
                </label>
        </th>
        <td>
            <p class="regular-text ">
            <?php echo plugin_dir_url(__DIR__)."landing.php (shall be registered on API user in Payway)"?>
            </p>
        </td>
    </tr>
<?php }

function tulo_server_render_bool_option_setting($label, $name, $helper = null, $disabled = false)
{

    $value = get_option($name);
?>

    <tr>
	    <th scope="row">
                <label for="<?php echo $name ?>">
                    <?php echo esc_html( $label ); ?>
                </label>
        </th>
        <td>
            <input <?php echo $disabled==true ? "disabled": ""?> class="regular-checkbox " type="checkbox" name="<?php echo $name ?>" id="<?php echo $name ?>" <?php echo $value ? 'checked="checked"':''?> />
            <?php if($helper != null){
                      echo $helper;
                  } ?>
        </td>
    </tr>
<?php
}

function tulo_server_render_env_setting()
{
    $key = 'tulo_environment';
    $value = get_option($key);
    ?>

    <tr>
	    <th scope="row">
                <label for="<?php echo $key ?>">
                    <?php _e('Environment', 'tulo'); ?>
                </label>
        </th>
    <td>
        <select name="<?php echo $key ?>" id="<?php echo $key ?>" >
            <option value="prod" <?php echo $value == 'prod' ? 'selected="selected"':'' ?>>prod</option>
            <option value="stage" <?php echo $value == 'stage' ? 'selected="selected"':'' ?>>stage</option>
        </select>
        </td>
    </tr>
<?php }


function tulo_server_render_required_setting_not_loggedin()
{
    $key = 'tulo_permission_required_not_loggedin';
    $value = get_option($key);
    ?>
    <tr>
	    <th scope="row">
            <label for="<?php echo $key ?>">
                <?php _e('If permission required', 'tulo'); ?><br />
                <i><?php _e('Code will be rendered if product is missing and user is not logged in:', 'tulo'); ?></i>
            </label>
        </th>
        <td>
            <textarea name="<?php echo $key ?>" class="tulo_permission_required"><?php echo $value ?></textarea>
        </td>
    </tr>
<?php

}

function tulo_server_render_required_setting_loggedin()
{
    $key = 'tulo_permission_required_loggedin';
    $value = get_option($key);
    ?>
    <tr>
	    <th scope="row">
            <label for="<?php echo $key ?>">
                <?php _e('If permission required', 'tulo'); ?><br />
                <i><?php _e('Code will be rendered if product is missing and user already logged in:', 'tulo'); ?></i>
            </label>
        </th>
        <td>
            <textarea name="<?php echo $key ?>" class="tulo_permission_required"><?php echo $value ?></textarea>
        </td>
    </tr>
<?php

}

function tulo_server_render_product_list()
{
?>
<h2><?php _e('Available products', 'tulo') ?></h2>

<table class="form-table tulo-products"  ng-controller="ProductListController">
    <tr class="tulo_product_row {{product.productid}}" ng-repeat="product in model.Products">
        <th scope="row">
            <?php _e('Productname', 'tulo'); ?>
            <input type="text" class="label" ng-model="product.label">

        </th>
        <td>
            <?php _e('Productkey', 'tulo') ?>:
            <input type="text" class="productid" ng-model="product.productid">
            <?php _e('Paywallkey', 'tulo') ?>:
            <input type="text" class="productid" ng-model="product.paywallkey">
            <a class="delete" ng-click="delete(product)"><?php _e('Delete', 'tulo') ?></a>
            <p>
            <?php _e('Buy info', 'tulo') ?>:<br>
            <i><?php _e('Code below will be rendered if this product is required', 'tulo') ?></i>
            </p>
            <textarea class="buy-info" ng-model="product.buyinfo"></textarea>
            <br><?php _e('Useful shortodes', 'tulo') ?>:
            <div class="shortcodes">
                <div class="button" ng-click="insertShortcode($event, product)">[tulo_buy_button product="{{product.productid}}"]</div>
                <div class="button" ng-click="insertShortcode($event, product, 'tulo_product_link')">[tulo_product_link product="{{product.productid}}"]</div>
            </div>
        </td>
    </tr>
    <tr>
        <td>
            <a class="tulo_add_product" ng-click="addProduct()"><?php _e('Add product', 'tulo'); ?></a>
            <textarea name="tulo_products_val">{{model.Products}}</textarea>
        </td>
    </tr>

    </table>


    <?php
}
function get_admin_page_url(string $menu_slug, $query = null, array $esc_options = []) : string
{
    $url = menu_page_url($menu_slug, false);

    if($query) {
        $url .= '&' . (is_array($query) ? http_build_query($query) : (string) $query);
    }

    return esc_url($url, ...$esc_options);
}

function tulo_server_article_purchase() {
    $active_key = 'tulo_article_purchase_enabled';
    $active_value = get_option($active_key);  

?>
    <h2><?php _e('Article purchases', 'tulo') ?></h2>
    <table class="form-table">
        <tr>
            <th scope="row">
                <label for="<?php echo $active_key; ?>">
                    <?php _e('Article purchases enabled', 'tulo'); ?>                    
                </label>
                
            </th>
            <td>
                <input class="regular-checkbox" type="checkbox" name="<?php echo $active_key; ?>" id="<?php echo $active_key?>" <?php echo $active_value ? 'checked="checked"':''?>">
                <i><?php _e('Check if article purchases are enabled in Tulo Payway', 'tulo'); ?></i>
            </td>
        </tr>
    </table>
<?php
}

function tulo_server_render_exceptions() {
    $whitelist_key = 'tulo_whitelist_ip';
    $whitelist_value = get_option($whitelist_key);  
    $headername_key = 'tulo_except_header_name';
    $headername_value = get_option($headername_key);
    $headervalue_key = 'tulo_except_header_value';
    $headervalue_value = get_option($headervalue_key);
    $proxies_key = 'tulo_trusted_proxies';
    $proxies_value = get_option($proxies_key);
    $botagents_key = 'tulo_bot_user_agents';
    // Prefill with the saved list, or the defaults if the option is not set.
    $botagents_value = implode("\n", Tulo_Payway_API_SSO2::get_saved_bot_user_agents());
 ?>
    <h2><?php _e('SSO Exceptions', 'tulo') ?></h2>
    <table class="form-table">
    <tr>
            <th scope="row">
                <label for="<?php echo $headername_key; ?>">
                    <?php _e('HTTP Header name for exception', 'tulo'); ?>                    
                </label>
                
            </th>
            <td>
                <input class="regular-text" type="text" name="<?php echo $headername_key; ?>" value="<?php echo $headername_value; ?>">
                <i><?php _e('Full header name to check for SSO bypass. Example: "HTTP_TULO_BYPASS"', 'tulo'); ?></i>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo $headervalue_key; ?>">
                    <?php _e('Header value for exception', 'tulo'); ?>                    
                </label>
                
            </th>
            <td>
                <input class="regular-text" type="text" name="<?php echo $headervalue_key; ?>" value="<?php echo $headervalue_value; ?>">
                <i><?php _e('Header should have this value to enable SSO bypass', 'tulo'); ?>.
                <?php _e('The header exception is disabled while this value is empty.', 'tulo'); ?></i>
            </td>
        </tr>
            
        <tr>
            <th scope="row">
                <label for="<?php echo $whitelist_key; ?>">
                    <?php _e('Whitelist IP Addresses', 'tulo'); ?>
                    <i><?php _e('Separate the ip addresses with a new row', 'tulo'); ?></i>    
                </label>
            </th>
            <td>
                <textarea name="<?php echo $whitelist_key; ?>" class="tulo_whitelist_ip"><?php echo $whitelist_value; ?></textarea>
                <p class="description"><?php _e('One entry per row: a single address or a CIDR range, for example 10.0.0.0/24.', 'tulo'); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo $proxies_key; ?>">
                    <?php _e('Trusted proxies', 'tulo'); ?>
                    <i><?php _e('Separate the ip addresses with a new row', 'tulo'); ?></i>
                </label>
            </th>
            <td>
                <textarea name="<?php echo $proxies_key; ?>" id="<?php echo $proxies_key; ?>" class="tulo_trusted_proxies"><?php echo esc_textarea($proxies_value); ?></textarea>
                <p class="description"><?php _e('IP addresses of your own load balancers, reverse proxies or CDN servers. Leave empty if the site is not behind a proxy.', 'tulo'); ?></p>
                <p class="description"><?php _e('One entry per row: a single address or a CIDR range, for example 10.0.0.0/24.', 'tulo'); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row">
             <?php _e('How IP addresses are checked', 'tulo'); ?>
            </th>
            <td>
                <?php _e('Whitelisted IP addresses are matched against the connecting address (REMOTE_ADDR). If that address is a trusted proxy, the client address from X-Forwarded-For is matched as well.', 'tulo'); ?>
            </td>
        </tr>
        <tr>
            <th scope="row">
                <label for="<?php echo $botagents_key; ?>">
                    <?php _e('Bot user agents', 'tulo'); ?>
                    <i><?php _e('One name per line', 'tulo'); ?></i>
                </label>
            </th>
            <td>
                <textarea name="<?php echo $botagents_key; ?>" id="<?php echo $botagents_key; ?>" class="tulo_bot_user_agents"><?php echo esc_textarea($botagents_value); ?></textarea>
                <p>
                    <button type="button" class="button" data-defaults="<?php echo esc_attr(implode("\n", Tulo_Payway_API_SSO2::DEFAULT_BOT_USER_AGENTS)); ?>" onclick="document.getElementById('<?php echo $botagents_key; ?>').value = this.dataset.defaults;"><?php _e('Restore default list', 'tulo'); ?></button>
                </p>
                <p class="description"><?php _e('Requests whose User-Agent contains any of these names (case-insensitive) are treated as bots and skip SSO identification. An empty value disables bot detection.', 'tulo'); ?></p>
            </td>
        </tr>
    </table>
    <?php
}


function tulo_server_render_whitelist_ips() {
  $key = 'tulo_whitelist_ip';
  $value = get_option($key);
?>
  <tr>
    <th scope="row">
      <label for="<?php echo $key; ?>">
        <?php _e('Whitelist IP Addresses', 'tulo'); ?>
        <i><?php _e('Separate the ip addresses with a new row', 'tulo'); ?></i>
      </label>
    </th>
    <td>
      <textarea name="<?php echo $key; ?>" class="tulo_whitelist_ip"><?php echo $value; ?></textarea>
    </td>
  </tr>

<?php
}

?>

<div class="wrap" ng-app="tulo.admin">

    <?php if (get_option("tulo_paywall_enabled") == "on"): ?>
        <div class="notice notice-warning">
            <p>
                <?php 
                    $url = get_admin_page_url("wp-tulo-paywall");
                    $warning = __('Tulo Paywall is enabled on this website! See <a href=%s>Tulo Paywall Settings</a> for additional settings.', 'tulo');
                    $warning = sprintf($warning, $url);
                    echo $warning;
                ?>
            </p>
        </div>
    <?php endif ?>

    <h1><?php esc_html_e( 'Tulo settings', 'tulo'); ?></h1>


  <form name="form" action="" method="post" id="tulo-server-options">
  <?php wp_nonce_field('tulo_payway_settings') ?>
  <input type="hidden" name="action" value="update" />
  <table class="form-table">
      <?php
      tulo_server_render_bool_option_setting(__('Tulo active?', 'tulo'), 'tulo_plugin_active', __('Help plugin active', 'tulo'));
      tulo_server_render_bool_option_setting(__('Tulo debug log active?', 'tulo'), 'tulo_debug_log_active', __('Help debug log active', 'tulo'));
      tulo_server_render_bool_option_setting(__('SSO session for restricted content only?', 'tulo'), 'tulo_session_restricted_only', __('Help session restricted only', 'tulo'));
      tulo_server_render_text_option_setting(__('API Client id', 'tulo'), 'tulo_server_client_id');
      tulo_server_render_text_option_setting(__('API Secret', 'tulo'), 'tulo_server_secret');
      tulo_server_render_landing(__('Redirect url', 'tulo'), 'tulo_redirect_uri');
      tulo_server_render_text_option_setting(__('Authentication URL', 'tulo'), 'tulo_authentication_url');
      tulo_server_render_text_option_setting(__('Session refresh timeout', 'tulo'), 'tulo_session_refresh_timeout', __('seconds', 'tulo'));
      tulo_server_render_text_option_setting(__('Organisation id', 'tulo'), 'tulo_organisation_id');
      tulo_server_render_text_option_setting(__('Cookie domain', 'tulo'), 'tulo_cookie_domain', __('Help cookie domain.', 'tulo'));
      /*
      tulo_server_render_bool_option_setting(__('Expose account id', 'tulo'), 'tulo_expose_account_id', __('Help expose account id', 'tulo'), $disabled=true);
      tulo_server_render_bool_option_setting(__('Expose email', 'tulo'), 'tulo_expose_email', __('Help expose email', 'tulo'), $disabled=true);
      tulo_server_render_bool_option_setting(__('Expose customer number', 'tulo'), 'tulo_expose_customer_number', __('Help expose customer number', 'tulo'), $disabled=true);
      */

      $posttypes = Tulo_Payway_Server_Admin::get_post_types();

      foreach($posttypes as $post_type)
      {

          $posttypename = htmlentities($post_type['label']);
          $posttypename = strtolower($posttypename);

          $label = __('New %s are restricted', 'tulo');
          $label = sprintf($label, $posttypename);
          tulo_server_render_bool_option_setting($label, 'tulo_'.$post_type['name'].'_default_restricted');
      }

      tulo_server_render_env_setting();
      tulo_server_render_required_setting_not_loggedin();
      tulo_server_render_required_setting_loggedin();
      //tulo_server_render_whitelist_ips();
      ?>

  </table>
  <hr/>
  <?php tulo_server_render_product_list(); ?>
  <hr/>
  <?php tulo_server_article_purchase(); ?>
  <hr/>
  <?php tulo_server_render_exceptions(); ?>


  <?php submit_button( __( 'Save Changes' ), 'primary', 'Update' ); ?>

  </form>
</div>
