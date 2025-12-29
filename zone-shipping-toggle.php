<?php
/**
 * Plugin Name: Zone-Based Shipping Toggle & Scheduler
 * Description: Centralized control panel to toggle shipping methods ON/OFF and schedule auto-enable/disable across all WooCommerce shipping zones
 * Version: 1.0.1
 * Author: Eric Zaragoza
 * Author URI: https://eric-zaragoza-portfolio.vercel.app/
 * License: GPL-2.0+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain: zone-shipping-toggle
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * WC requires at least: 5.0
 * WC tested up to: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// Check if WooCommerce is active
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    return;
}

class WC_Zone_Shipping_Toggle {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Admin menu
        add_action('admin_menu', array($this, 'add_admin_menu'));
        
        // AJAX handlers
        add_action('wp_ajax_toggle_shipping_method', array($this, 'ajax_toggle_shipping_method'));
        add_action('wp_ajax_save_shipping_schedule', array($this, 'ajax_save_shipping_schedule'));
        add_action('wp_ajax_delete_shipping_schedule', array($this, 'ajax_delete_shipping_schedule'));
        add_action('wp_ajax_refresh_wc_shipping_table', array($this, 'ajax_refresh_wc_shipping_table'));
        add_action('wp_ajax_run_schedules_now', array($this, 'ajax_run_schedules_now'));
        add_action('wp_ajax_clear_schedule_history', array($this, 'ajax_clear_schedule_history'));
        add_action('wp_ajax_check_due_schedules', array($this, 'ajax_check_due_schedules'));
        add_action('wp_ajax_get_method_schedules', array($this, 'ajax_get_method_schedules'));
        
        // Schedule check
        add_action('init', array($this, 'setup_cron'));
        add_action('zst_check_schedules', array($this, 'check_and_apply_schedules'));
        
        // Enqueue scripts
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }
    
    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('Shipping Zone Control', 'zone-shipping-toggle'),
            __('Shipping Control', 'zone-shipping-toggle'),
            'manage_woocommerce',
            'zone-shipping-control',
            array($this, 'render_control_panel')
        );
    }
    
    public function enqueue_scripts($hook) {
        // Add listener script for WooCommerce shipping page
        if (strpos($hook, 'wc-settings') !== false && isset($_GET['tab']) && $_GET['tab'] === 'shipping') {
            add_action('admin_footer', array($this, 'add_wc_refresh_script'));
        }
    }
    
    public function add_wc_refresh_script() {
        ?>
        <script>
        jQuery(document).ready(function($) {
            function refreshZoneShippingTable(zoneId) {
                const $zoneContainer = $('.wc-shipping-zone-method-rows').closest('table');
                if ($zoneContainer.length === 0) return;
                
                const urlParams = new URLSearchParams(window.location.search);
                const currentZoneId = urlParams.get('zone_id');
                
                if (currentZoneId != zoneId && zoneId != 'all') return;
                
                $zoneContainer.css('opacity', '0.5');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'refresh_wc_shipping_table',
                        zone_id: currentZoneId || 0,
                        nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                    },
                    success: function(response) {
                        if (response.success && response.data.html) {
                            $zoneContainer.replaceWith(response.data.html);
                            
                            if ($('.zst-refresh-notice').length === 0) {
                                $('body').append('<div class="zst-refresh-notice" style="position:fixed;top:32px;right:20px;background:#00a32a;color:#fff;padding:12px 20px;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,0.2);z-index:999999;font-size:13px;">✓ Shipping methods updated!</div>');
                                setTimeout(() => $('.zst-refresh-notice').fadeOut(() => $('.zst-refresh-notice').remove()), 3000);
                            }
                        }
                    },
                    complete: () => $zoneContainer.css('opacity', '1')
                });
            }
            
            // Listen for localStorage changes
            window.addEventListener('storage', function(e) {
                if (e.key === 'zst_refresh_trigger' && e.newValue) {
                    refreshZoneShippingTable(JSON.parse(e.newValue).zone_id);
                }
            });
            
            // Poll localStorage for same-tab updates
            let lastRefreshTime = 0;
            setInterval(function() {
                const refreshData = localStorage.getItem('zst_refresh_trigger');
                if (refreshData) {
                    const data = JSON.parse(refreshData);
                    if (Date.now() - data.timestamp < 2000 && data.timestamp > lastRefreshTime) {
                        lastRefreshTime = data.timestamp;
                        refreshZoneShippingTable(data.zone_id);
                    }
                }
            }, 1000);
            
            // Add manual refresh button
            if ($('.wc-shipping-zone-method-rows').length > 0 && $('.zst-manual-refresh').length === 0) {
                const currentZoneId = new URLSearchParams(window.location.search).get('zone_id');
                $('.wc-shipping-zone-methods').before('<button type="button" class="button zst-manual-refresh" style="margin-bottom:10px;">🔄 Refresh Shipping Methods</button>');
                $(document).on('click', '.zst-manual-refresh', (e) => {
                    e.preventDefault();
                    refreshZoneShippingTable(currentZoneId || 0);
                });
            }
        });
        </script>
        <?php
    }
    
    public function setup_cron() {
        // Remove old cron if exists
        $timestamp = wp_next_scheduled('zst_check_schedules');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'zst_check_schedules');
        }
        
        // Schedule new cron - every minute
        if (!wp_next_scheduled('zst_check_schedules')) {
            wp_schedule_event(time(), 'zst_every_minute', 'zst_check_schedules');
        }
        
        // Add custom cron schedule
        add_filter('cron_schedules', array($this, 'add_cron_schedule'));
    }
    
    public function add_cron_schedule($schedules) {
        if (!isset($schedules['zst_every_minute'])) {
            $schedules['zst_every_minute'] = array(
                'interval' => 60,
                'display'  => __('Every Minute', 'zone-shipping-toggle')
            );
        }
        return $schedules;
    }
    
    public function render_control_panel() {
        $schedules_count = count($this->get_all_schedules());
        $next_run = wp_next_scheduled('zst_check_schedules');
        ?>
        <div class="wrap">
            <h1><?php _e('Shipping Zone Control Panel', 'zone-shipping-toggle'); ?></h1>
            <p><?php _e('Manage all shipping methods across zones with one-click toggles and automated scheduling.', 'zone-shipping-toggle'); ?></p>
            
            <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON): ?>
                <div class="notice notice-warning">
                    <p><strong><?php _e('WordPress Cron is disabled.', 'zone-shipping-toggle'); ?></strong> 
                    <?php _e('Schedules will only work if you have set up a system cron job.', 'zone-shipping-toggle'); ?></p>
                </div>
            <?php endif; ?>
            
            <?php if ($next_run): ?>
                <div class="notice notice-info" style="border-left-color:#00a32a;">
                    <p><strong>⏰ <?php _e('Schedule System Status:', 'zone-shipping-toggle'); ?></strong> 
                    <?php printf(__('Active - Next check in %s', 'zone-shipping-toggle'), human_time_diff(time(), $next_run)); ?></p>
                </div>
            <?php else: ?>
                <div class="notice notice-warning">
                    <p><strong><?php _e('Warning:', 'zone-shipping-toggle'); ?></strong> 
                    <?php _e('Cron job is not scheduled. Try deactivating and reactivating the plugin.', 'zone-shipping-toggle'); ?></p>
                </div>
            <?php endif; ?>
            
            <div style="background:#fff;border:1px solid #ccd0d4;border-radius:4px;padding:15px;margin:20px 0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
                <div>
                    <strong><?php _e('Scheduled Tasks:', 'zone-shipping-toggle'); ?></strong>
                    <span id="schedule_count"><?php echo $schedules_count; ?></span> <?php _e('pending', 'zone-shipping-toggle'); ?>
                </div>
                <div style="display:flex;gap:10px;">
                    <button type="button" class="button" id="view_history">📋 <?php _e('View History', 'zone-shipping-toggle'); ?></button>
                    <button type="button" class="button button-primary" id="run_schedules_now">⚡ <?php _e('Check & Run Schedules Now', 'zone-shipping-toggle'); ?></button>
                </div>
            </div>
            
            <!-- History Modal -->
            <div id="historyModal" class="zst-modal">
                <div class="zst-modal-content">
                    <div class="zst-modal-header">
                        <h2><?php _e('Schedule Execution History', 'zone-shipping-toggle'); ?></h2>
                        <span class="zst-modal-close">&times;</span>
                    </div>
                    <div class="zst-modal-body">
                        <div id="historyContent" style="max-height:500px;overflow-y:auto;">
                            <?php $this->render_history(); ?>
                        </div>
                        <div style="margin-top:15px;padding-top:15px;border-top:1px solid #e5e5e5;text-align:right;">
                            <button type="button" class="button" id="clear_history">🗑️ <?php _e('Clear History', 'zone-shipping-toggle'); ?></button>
                        </div>
                    </div>
                </div>
            </div>
            
            <?php $this->render_styles(); ?>
            
            <div class="zst-container">
                <?php $this->render_zones(); ?>
            </div>
            
            <!-- Schedule Modal -->
            <div id="scheduleModal" class="zst-modal">
                <div class="zst-modal-content">
                    <div class="zst-modal-header">
                        <h2><?php _e('Schedule Shipping Method', 'zone-shipping-toggle'); ?></h2>
                        <span class="zst-modal-close">&times;</span>
                    </div>
                    <div class="zst-modal-body">
                        <div class="zst-current-time">
                            <div style="font-size:12px;color:#666;margin-bottom:5px;"><?php _e('Current Server Time:', 'zone-shipping-toggle'); ?></div>
                            <strong id="current_datetime_display"><?php echo current_time('F j, Y - g:i A'); ?></strong>
                        </div>
                        
                        <form id="scheduleForm">
                            <input type="hidden" id="schedule_zone_id" name="zone_id">
                            <input type="hidden" id="schedule_instance_id" name="instance_id">
                            <input type="hidden" id="schedule_method_id" name="method_id">
                            
                            <div class="zst-form-group">
                                <label><?php _e('Method Name:', 'zone-shipping-toggle'); ?></label>
                                <input type="text" id="schedule_method_name" readonly>
                            </div>
                            
                            <div class="zst-form-group">
                                <label for="schedule_action"><?php _e('Action:', 'zone-shipping-toggle'); ?></label>
                                <select id="schedule_action" name="action" required>
                                    <option value="enable"><?php _e('Enable', 'zone-shipping-toggle'); ?></option>
                                    <option value="disable"><?php _e('Disable', 'zone-shipping-toggle'); ?></option>
                                </select>
                            </div>
                            
                            <div class="zst-form-group">
                                <label for="schedule_date"><?php _e('Date:', 'zone-shipping-toggle'); ?></label>
                                <input type="date" id="schedule_date" name="date" required>
                                <div class="zst-quick-time-btns">
                                    <button type="button" class="zst-quick-time-btn" data-action="today"><?php _e('Today', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="tomorrow"><?php _e('Tomorrow', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="next-week"><?php _e('+1 Week', 'zone-shipping-toggle'); ?></button>
                                </div>
                            </div>
                            
                            <div class="zst-form-group">
                                <label for="schedule_time"><?php _e('Time:', 'zone-shipping-toggle'); ?></label>
                                <input type="time" id="schedule_time" name="time" required>
                                <div class="zst-quick-time-btns">
                                    <button type="button" class="zst-quick-time-btn" data-action="now"><?php _e('Now', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="+1h"><?php _e('+1 Hour', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="+2h"><?php _e('+2 Hours', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="midnight"><?php _e('Midnight', 'zone-shipping-toggle'); ?></button>
                                    <button type="button" class="zst-quick-time-btn" data-action="noon"><?php _e('Noon', 'zone-shipping-toggle'); ?></button>
                                </div>
                            </div>
                            
                            <button type="submit" class="button button-primary"><?php _e('Save Schedule', 'zone-shipping-toggle'); ?></button>
                        </form>
                        
                        <div id="schedulesList" class="zst-schedule-list" style="display:none;">
                            <h3><?php _e('Active Schedules:', 'zone-shipping-toggle'); ?></h3>
                            <div id="schedulesContent"></div>
                        </div>
                    </div>
                </div>
            </div>
            
            <?php $this->render_scripts(); ?>
        </div>
        <?php
    }
    
    private function render_styles() {
        ?>
        <style>
            .zst-container { max-width: 1200px; margin: 20px 0; }
            .zst-zone-card { background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; margin-bottom: 20px; box-shadow: 0 1px 1px rgba(0,0,0,.04); }
            .zst-zone-header { background: #f6f7f7; padding: 15px 20px; border-bottom: 1px solid #ccd0d4; font-weight: 600; font-size: 14px; }
            .zst-methods-table { width: 100%; border-collapse: collapse; }
            .zst-methods-table th { background: #fafafa; padding: 12px 20px; text-align: left; font-weight: 600; font-size: 13px; border-bottom: 1px solid #e5e5e5; }
            .zst-methods-table td { padding: 15px 20px; border-bottom: 1px solid #f0f0f1; }
            .zst-methods-table tr:last-child td { border-bottom: none; }
            .zst-toggle { position: relative; display: inline-block; width: 50px; height: 24px; }
            .zst-toggle input { opacity: 0; width: 0; height: 0; }
            .zst-slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #ccc; transition: .3s; border-radius: 24px; }
            .zst-slider:before { position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%; }
            input:checked + .zst-slider { background-color: #2271b1; }
            input:checked + .zst-slider:before { transform: translateX(26px); }
            .zst-status-badge { display: inline-block; padding: 4px 10px; border-radius: 3px; font-size: 12px; font-weight: 500; }
            .zst-status-enabled { background: #d4edda; color: #155724; }
            .zst-status-disabled { background: #f8d7da; color: #721c24; }
            .zst-schedule-btn { padding: 6px 12px; font-size: 13px; cursor: pointer; }
            .zst-modal { display: none; position: fixed; z-index: 100000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); }
            .zst-modal-content { background-color: #fff; margin: 5% auto; padding: 20px; border: 1px solid #888; width: 600px; max-width: 90%; max-height: 85vh; overflow-y: auto; border-radius: 4px; box-shadow: 0 5px 15px rgba(0,0,0,0.3); }
            .zst-modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid #e5e5e5; }
            .zst-modal-close { font-size: 28px; font-weight: bold; cursor: pointer; color: #666; }
            .zst-form-group { margin-bottom: 15px; }
            .zst-form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
            .zst-form-group input, .zst-form-group select { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 3px; }
            .zst-current-time { background: #f0f6fc; border: 1px solid #0969da; border-radius: 4px; padding: 12px; margin-bottom: 15px; text-align: center; }
            .zst-current-time strong { font-size: 16px; color: #0969da; }
            .zst-quick-time-btns { display: flex; gap: 5px; margin-top: 8px; flex-wrap: wrap; }
            .zst-quick-time-btn { padding: 4px 10px; font-size: 11px; border: 1px solid #ddd; background: #f6f7f7; cursor: pointer; border-radius: 3px; }
            .zst-quick-time-btn:hover { background: #e9ecef; }
            .zst-schedule-list { margin-top: 10px; padding: 10px; background: #f9f9f9; border-radius: 3px; }
            .zst-schedule-item { padding: 8px; background: #fff; margin-bottom: 5px; border-radius: 3px; display: flex; justify-content: space-between; align-items: center; border: 1px solid #e5e5e5; }
            .zst-no-methods { padding: 20px; text-align: center; color: #666; font-style: italic; }
            .zst-loading { opacity: 0.6; }
            .zst-loading .zst-slider { cursor: wait; }
            @keyframes slideIn { from { transform: translateX(400px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
        </style>
        <?php
    }

    // CONTINUATION FROM PART 1 - Add this after render_styles()
    
    private function render_scripts() {
        ?>
        <script>
        jQuery(document).ready(function($) {
            // 🔒 MANUAL OVERRIDE LOCK - Prevents auto-sync from overriding user actions
            let manualOverride = {};
            
            function formatDate(date) {
                return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
            }
            
            function formatTime(date) {
                return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
            }
            
            function showNotification(type, message) {
                const className = 'zst-notification-' + type;
                const bgColor = type === 'success' ? '#00a32a' : '#dc3545';
                if ($('.' + className).length === 0) {
                    $('body').append(`<div class="${className}" style="position:fixed;top:32px;right:20px;background:${bgColor};color:#fff;padding:12px 20px;border-radius:4px;box-shadow:0 3px 10px rgba(0,0,0,0.3);z-index:999999;font-size:13px;animation:slideIn 0.3s ease;">${message}</div>`);
                    setTimeout(() => $('.' + className).fadeOut(function() { $(this).remove(); }), type === 'success' ? 3000 : 4000);
                }
            }
            
            function triggerWooCommerceRefresh(zoneId) {
                localStorage.setItem('zst_refresh_trigger', JSON.stringify({ zone_id: zoneId, timestamp: Date.now() }));
                setTimeout(() => localStorage.removeItem('zst_refresh_trigger'), 2000);
            }
            
            setInterval(function() {
                const now = new Date();
                $('#current_datetime_display').text(now.toLocaleString('en-US', { 
                    year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true 
                }));
            }, 1000);
            
            $(document).on('click', '.zst-quick-time-btn', function(e) {
                e.preventDefault();
                const action = $(this).data('action');
                const now = new Date();
                if (action === 'today') $('#schedule_date').val(formatDate(now));
                else if (action === 'tomorrow') { now.setDate(now.getDate() + 1); $('#schedule_date').val(formatDate(now)); }
                else if (action === 'next-week') { now.setDate(now.getDate() + 7); $('#schedule_date').val(formatDate(now)); }
                else if (action === 'now') $('#schedule_time').val(formatTime(now));
                else if (action === '+1h') { now.setHours(now.getHours() + 1); $('#schedule_time').val(formatTime(now)); }
                else if (action === '+2h') { now.setHours(now.getHours() + 2); $('#schedule_time').val(formatTime(now)); }
                else if (action === 'midnight') $('#schedule_time').val('00:00');
                else if (action === 'noon') $('#schedule_time').val('12:00');
            });
            
            // 🔒 CRITICAL FIX: Toggle handler with manual override
            function handleToggleChange() {
                const $toggle = $(this);
                const $row = $toggle.closest('tr');
                const instanceId = $toggle.data('instance-id');
                const zoneId = $toggle.data('zone-id');
                const methodId = $toggle.data('method-id');
                const enabled = $toggle.is(':checked');
                
                manualOverride[instanceId] = Date.now();
                $row.addClass('zst-loading');
                $toggle.prop('disabled', true);
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'toggle_shipping_method',
                        zone_id: zoneId,
                        instance_id: instanceId,
                        method_id: methodId,
                        enabled: enabled ? 'yes' : 'no',
                        nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                    },
                    success: function(response) {
                        if (response.success && response.data.db_updated && parseInt(response.data.db_value) === (enabled ? 1 : 0)) {
                            const $badge = $row.find('.zst-status-badge');
                            $badge.removeClass('zst-status-disabled zst-status-enabled')
                                  .addClass(enabled ? 'zst-status-enabled' : 'zst-status-disabled')
                                  .text(enabled ? '<?php _e('Enabled', 'zone-shipping-toggle'); ?>' : '<?php _e('Disabled', 'zone-shipping-toggle'); ?>');
                            
                            triggerWooCommerceRefresh(zoneId);
                            
                            let notificationMsg = '✓ Shipping method ' + (enabled ? 'enabled' : 'disabled') + ' successfully!';
                            if (response.data.schedules_deleted > 0) {
                                notificationMsg += ' (' + response.data.schedules_deleted + ' conflicting schedule' + (response.data.schedules_deleted > 1 ? 's' : '') + ' removed)';
                                $('#schedule_count').text(parseInt($('#schedule_count').text()) - response.data.schedules_deleted);
                                if ($('#scheduleModal').is(':visible') && $('#schedule_instance_id').val() == instanceId) {
                                    loadSchedules(zoneId, instanceId, methodId);
                                }
                            }
                            showNotification('success', notificationMsg);
                        } else {
                            $toggle.prop('checked', !enabled);
                            delete manualOverride[instanceId];
                            showNotification('error', '❌ ' + (response.data?.message || 'Failed to update'));
                        }
                    },
                    error: function() {
                        $toggle.prop('checked', !enabled);
                        delete manualOverride[instanceId];
                        showNotification('error', '❌ Connection error');
                    },
                    complete: function() {
                        $row.removeClass('zst-loading');
                        $toggle.prop('disabled', false);
                    }
                });
            }
            
            $('.zst-toggle input').on('change', handleToggleChange);
            
            $('.zst-schedule-btn').on('click', function() {
                const $btn = $(this);
                const zoneId = $btn.data('zone-id');
                const instanceId = $btn.data('instance-id');
                const methodId = $btn.data('method-id');
                const methodName = $btn.data('method-name');
                
                $('#schedule_zone_id').val(zoneId);
                $('#schedule_instance_id').val(instanceId);
                $('#schedule_method_id').val(methodId);
                $('#schedule_method_name').val(methodName);
                
                const now = new Date();
                $('#schedule_date').val(formatDate(now));
                $('#schedule_time').val(formatTime(now));
                loadSchedules(zoneId, instanceId, methodId);
                $('#scheduleModal').fadeIn();
            });
            
            function loadSchedules(zoneId, instanceId, methodId) {
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'get_method_schedules',
                        zone_id: zoneId,
                        instance_id: instanceId,
                        method_id: methodId,
                        nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                    },
                    success: function(response) {
                        if (response.success && response.data.schedules.length > 0) {
                            let html = '';
                            response.data.schedules.forEach(schedule => {
                                html += `<div class="zst-schedule-item">
                                    <div><strong>${schedule.action === 'enable' ? '✓ Enable' : '✗ Disable'}</strong> on ${schedule.date} at ${schedule.time}</div>
                                    <button class="button button-small zst-delete-schedule" data-id="${schedule.id}"><?php _e('Delete', 'zone-shipping-toggle'); ?></button>
                                </div>`;
                            });
                            $('#schedulesContent').html(html);
                            $('#schedulesList').show();
                        } else {
                            $('#schedulesList').hide();
                        }
                    }
                });
            }
            
            $('.zst-modal-close, .zst-modal').on('click', function(e) {
                if (e.target === this) $('.zst-modal').fadeOut();
            });
            
            $('#view_history').on('click', () => $('#historyModal').fadeIn());
            
            $('#clear_history').on('click', function() {
                if (!confirm('<?php _e('Are you sure you want to clear all schedule history?', 'zone-shipping-toggle'); ?>')) return;
                $.post(ajaxurl, {
                    action: 'clear_schedule_history',
                    nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                }, () => location.reload());
            });
            
            $('#scheduleForm').on('submit', function(e) {
                e.preventDefault();
                const formData = {
                    action: 'save_shipping_schedule',
                    zone_id: $('#schedule_zone_id').val(),
                    instance_id: $('#schedule_instance_id').val(),
                    method_id: $('#schedule_method_id').val(),
                    schedule_action: $('#schedule_action').val(),
                    date: $('#schedule_date').val(),
                    time: $('#schedule_time').val(),
                    nonce: '<?php echo wp_create_nonce('zst_schedule_nonce'); ?>'
                };
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: formData,
                    success: function(response) {
                        if (response.success) {
                            showNotification('success', '✓ Schedule saved successfully!');
                            const newSchedule = response.data.schedule;
                            const scheduleHtml = `<div class="zst-schedule-item">
                                <div><strong>${newSchedule.action === 'enable' ? '✓ Enable' : '✗ Disable'}</strong> on ${newSchedule.date} at ${newSchedule.time}</div>
                                <button class="button button-small zst-delete-schedule" data-id="${newSchedule.id}"><?php _e('Delete', 'zone-shipping-toggle'); ?></button>
                            </div>`;
                            if ($('#schedulesList').is(':hidden')) $('#schedulesList').show();
                            $('#schedulesContent').append(scheduleHtml);
                            $('#schedule_action').val('enable');
                            const now = new Date();
                            $('#schedule_date').val(formatDate(now));
                            $('#schedule_time').val(formatTime(now));
                            $('#schedule_count').text(parseInt($('#schedule_count').text()) + 1);
                        } else {
                            showNotification('error', '❌ ' + (response.data?.message || 'Error saving schedule'));
                        }
                    },
                    error: function() {
                        showNotification('error', '❌ Connection error');
                    }
                });
            });
            
            $(document).on('click', '.zst-delete-schedule', function() {
                if (!confirm('<?php _e('Are you sure you want to delete this schedule?', 'zone-shipping-toggle'); ?>')) return;
                const $scheduleItem = $(this).closest('.zst-schedule-item');
                const scheduleId = $(this).data('id');
                $.post(ajaxurl, {
                    action: 'delete_shipping_schedule',
                    schedule_id: scheduleId,
                    nonce: '<?php echo wp_create_nonce('zst_schedule_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        $scheduleItem.fadeOut(300, function() {
                            $(this).remove();
                            if ($('#schedulesContent .zst-schedule-item').length === 0) $('#schedulesList').hide();
                        });
                        $('#schedule_count').text(parseInt($('#schedule_count').text()) - 1);
                        showNotification('success', '✓ Schedule deleted');
                    } else {
                        showNotification('error', '❌ Failed to delete schedule');
                    }
                });
            });
            
            // 🔒 CRITICAL FIX: Protected auto-sync with manual override check
            function checkDueSchedules() {
                $.post(ajaxurl, {
                    action: 'check_due_schedules',
                    nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        $('#schedule_count').text(response.data.pending_schedules);
                        
                        $('.zst-toggle input').each(function() {
                            const $toggle = $(this);
                            const $row = $toggle.closest('tr');
                            const instanceId = $toggle.data('instance-id');
                            const state = response.data.states[instanceId];
                            const currentState = $toggle.is(':checked');
                            
                            // 🔒 PROTECTION: Don't update if recently manually changed
                            const lastManual = manualOverride[instanceId] || 0;
                            const now = Date.now();
                            if (now - lastManual < 10000) return;
                            
                            if (state && (state.enabled === 1) !== currentState) {
                                $toggle.off('change', handleToggleChange);
                                $toggle.prop('checked', state.enabled === 1);
                                
                                const $badge = $row.find('.zst-status-badge');
                                $badge.removeClass('zst-status-disabled zst-status-enabled')
                                      .addClass(state.enabled === 1 ? 'zst-status-enabled' : 'zst-status-disabled')
                                      .text(state.enabled === 1 ? '<?php _e('Enabled', 'zone-shipping-toggle'); ?>' : '<?php _e('Disabled', 'zone-shipping-toggle'); ?>');
                                
                                $toggle.on('change', handleToggleChange);
                                $row.css('background-color', '#d4edda');
                                setTimeout(() => $row.css('background-color', ''), 3000);
                                triggerWooCommerceRefresh(state.zone_id);
                            }
                        });
                        
                        if (response.data.applied_count > 0 && $('.zst-auto-refresh-notice').length === 0) {
                            $('body').append('<div class="zst-auto-refresh-notice" style="position:fixed;top:32px;right:20px;background:#00a32a;color:#fff;padding:15px 25px;border-radius:4px;box-shadow:0 3px 10px rgba(0,0,0,0.3);z-index:999999;font-size:14px;font-weight:600;">✓ Schedule executed! ' + response.data.applied_count + ' method(s) updated.</div>');
                            setTimeout(() => $('.zst-auto-refresh-notice').fadeOut(() => $('.zst-auto-refresh-notice').remove()), 5000);
                        }
                    }
                });
            }
            
            // Reduced from 5s to 15s to minimize race conditions
            setInterval(checkDueSchedules, 15000);
            setTimeout(checkDueSchedules, 1000);
            document.addEventListener('visibilitychange', () => { if (!document.hidden) checkDueSchedules(); });
            
            $('#run_schedules_now').on('click', function() {
                const $btn = $(this);
                const originalText = $btn.text();
                $btn.prop('disabled', true).text('⏳ Checking...');
                $.post(ajaxurl, {
                    action: 'run_schedules_now',
                    nonce: '<?php echo wp_create_nonce('zst_toggle_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        alert('✓ ' + response.data.message);
                        location.reload();
                    }
                }).always(() => $btn.prop('disabled', false).text(originalText));
            });
        });
        </script>
        <?php
    }
    
    private function render_zones() {
        $zones = WC_Shipping_Zones::get_zones();
        $zones[0] = array(
            'zone_id' => 0,
            'zone_name' => __('Rest of World', 'zone-shipping-toggle'),
            'formatted_zone_location' => __('Locations not covered by your other zones', 'zone-shipping-toggle'),
            'shipping_methods' => WC_Shipping_Zones::get_zone(0)->get_shipping_methods()
        );
        
        foreach ($zones as $zone_data) {
            $zone_id = $zone_data['zone_id'];
            $zone_name = $zone_data['zone_name'];
            $methods = $zone_data['shipping_methods'];
            ?>
            <div class="zst-zone-card">
                <div class="zst-zone-header">
                    <?php echo esc_html($zone_name); ?>
                    <?php if (!empty($zone_data['formatted_zone_location'])): ?>
                        <span style="font-weight:normal;color:#666;margin-left:10px;">(<?php echo esc_html($zone_data['formatted_zone_location']); ?>)</span>
                    <?php endif; ?>
                </div>
                
                <?php if (empty($methods)): ?>
                    <div class="zst-no-methods"><?php _e('No shipping methods configured for this zone.', 'zone-shipping-toggle'); ?></div>
                <?php else: ?>
                    <table class="zst-methods-table">
                        <thead>
                            <tr>
                                <th><?php _e('Shipping Method', 'zone-shipping-toggle'); ?></th>
                                <th><?php _e('Method ID', 'zone-shipping-toggle'); ?></th>
                                <th><?php _e('Status', 'zone-shipping-toggle'); ?></th>
                                <th><?php _e('Toggle', 'zone-shipping-toggle'); ?></th>
                                <th><?php _e('Schedule', 'zone-shipping-toggle'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($methods as $method): 
                                $is_enabled = $method->enabled === 'yes';
                                $method_title = $method->get_title();
                                $method_id = $method->id;
                                $instance_id = $method->get_instance_id();
                            ?>
                                <tr>
                                    <td><strong><?php echo esc_html($method_title); ?></strong></td>
                                    <td><code><?php echo esc_html($method_id); ?></code></td>
                                    <td>
                                        <span class="zst-status-badge <?php echo $is_enabled ? 'zst-status-enabled' : 'zst-status-disabled'; ?>">
                                            <?php echo $is_enabled ? __('Enabled', 'zone-shipping-toggle') : __('Disabled', 'zone-shipping-toggle'); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <label class="zst-toggle">
                                            <input type="checkbox" <?php checked($is_enabled); ?>
                                                   data-zone-id="<?php echo esc_attr($zone_id); ?>"
                                                   data-instance-id="<?php echo esc_attr($instance_id); ?>"
                                                   data-method-id="<?php echo esc_attr($method_id); ?>">
                                            <span class="zst-slider"></span>
                                        </label>
                                    </td>
                                    <td>
                                        <button class="button zst-schedule-btn" 
                                                data-zone-id="<?php echo esc_attr($zone_id); ?>"
                                                data-instance-id="<?php echo esc_attr($instance_id); ?>"
                                                data-method-id="<?php echo esc_attr($method_id); ?>"
                                                data-method-name="<?php echo esc_attr($method_title); ?>">
                                            <?php _e('Schedule', 'zone-shipping-toggle'); ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
            <?php
        }
    }
    
    // 🔒 FIXED: Toggle with schedule deletion
    public function ajax_toggle_shipping_method() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $instance_id = isset($_POST['instance_id']) ? intval($_POST['instance_id']) : 0;
        $method_id = isset($_POST['method_id']) ? sanitize_text_field($_POST['method_id']) : '';
        $zone_id = isset($_POST['zone_id']) ? intval($_POST['zone_id']) : 0;
        $enabled = isset($_POST['enabled']) && $_POST['enabled'] === 'yes' ? 1 : 0;
        
        global $wpdb;
        $table_name = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        $result = $wpdb->update($table_name, array('is_enabled' => $enabled), array('instance_id' => $instance_id), array('%d'), array('%d'));
        
        $option_key = 'woocommerce_' . $method_id . '_' . $instance_id . '_settings';
        $settings = get_option($option_key, array());
        if (!is_array($settings)) $settings = array();
        $settings['enabled'] = $enabled ? 'yes' : 'no';
        update_option($option_key, $settings);
        
        delete_transient('wc_shipping_method_count');
        wp_cache_delete('shipping_zones', 'woocommerce');
        wp_cache_flush();
        if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients();
        WC_Cache_Helper::invalidate_cache_group('shipping_zones');
        WC_Cache_Helper::get_transient_version('shipping', true);
        
        // DELETE CONFLICTING SCHEDULES
        $schedules = get_option('zst_shipping_schedules', array());
        $deleted_count = 0;
        $target_action = $enabled ? 'disable' : 'enable';
        $schedules = array_values(array_filter($schedules, function($schedule) use ($zone_id, $instance_id, $method_id, $target_action, &$deleted_count) {
            $is_same_method = $schedule['zone_id'] == $zone_id && $schedule['instance_id'] == $instance_id && $schedule['method_id'] == $method_id;
            if ($is_same_method && $schedule['action'] == $target_action) {
                $deleted_count++;
                return false;
            }
            return true;
        }));
        update_option('zst_shipping_schedules', $schedules);
        
        $verify_query = $wpdb->get_row($wpdb->prepare("SELECT is_enabled FROM {$table_name} WHERE instance_id = %d", $instance_id));
        $db_value = isset($verify_query->is_enabled) ? $verify_query->is_enabled : null;
        
        if ($result !== false && $db_value == $enabled) {
            $message = __('Shipping method updated successfully', 'zone-shipping-toggle');
            if ($deleted_count > 0) {
                $message .= sprintf(__(' (%d conflicting schedule%s removed)', 'zone-shipping-toggle'), $deleted_count, $deleted_count > 1 ? 's' : '');
            }
            wp_send_json_success(array('message' => $message, 'db_updated' => true, 'db_value' => $db_value, 'schedules_deleted' => $deleted_count));
        } else {
            wp_send_json_error(array('message' => __('Failed to update database', 'zone-shipping-toggle')));
        }
    }

    
    public function ajax_save_shipping_schedule() {
        check_ajax_referer('zst_schedule_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $zone_id = isset($_POST['zone_id']) ? intval($_POST['zone_id']) : 0;
        $instance_id = isset($_POST['instance_id']) ? intval($_POST['instance_id']) : 0;
        $method_id = isset($_POST['method_id']) ? sanitize_text_field($_POST['method_id']) : '';
        $action = isset($_POST['schedule_action']) ? sanitize_text_field($_POST['schedule_action']) : '';
        $date = isset($_POST['date']) ? sanitize_text_field($_POST['date']) : '';
        $time = isset($_POST['time']) ? sanitize_text_field($_POST['time']) : '';
        
        if (!in_array($action, array('enable', 'disable')) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time) || !preg_match('/^[a-z0-9_]+$/', $method_id)) {
            wp_send_json_error(array('message' => __('Invalid data', 'zone-shipping-toggle')));
        }
        
        $schedule = array(
            'id' => uniqid('zst_', true),
            'zone_id' => $zone_id,
            'instance_id' => $instance_id,
            'method_id' => $method_id,
            'action' => $action,
            'date' => $date,
            'time' => $time,
            'created' => current_time('mysql'),
            'created_by' => get_current_user_id()
        );
        
        $schedules = get_option('zst_shipping_schedules', array());
        $schedules[] = $schedule;
        update_option('zst_shipping_schedules', $schedules, false);
        
        wp_send_json_success(array('message' => __('Schedule saved', 'zone-shipping-toggle'), 'schedule' => $schedule));
    }
    
    public function ajax_delete_shipping_schedule() {
        check_ajax_referer('zst_schedule_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $schedule_id = sanitize_text_field($_POST['schedule_id']);
        $schedules = get_option('zst_shipping_schedules', array());
        $schedules = array_values(array_filter($schedules, function($s) use ($schedule_id) { return $s['id'] !== $schedule_id; }));
        update_option('zst_shipping_schedules', $schedules);
        wp_send_json_success();
    }
    
    public function ajax_refresh_wc_shipping_table() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $zone_id = isset($_POST['zone_id']) ? intval($_POST['zone_id']) : 0;
        $zone = WC_Shipping_Zones::get_zone($zone_id);
        $methods = $zone->get_shipping_methods();
        
        ob_start();
        ?>
        <table class="wc-shipping-zone-methods widefat">
            <thead>
                <tr>
                    <th class="wc-shipping-zone-method-sort"></th>
                    <th class="wc-shipping-zone-method-title"><?php esc_html_e('Title', 'woocommerce'); ?></th>
                    <th class="wc-shipping-zone-method-enabled"><?php esc_html_e('Enabled', 'woocommerce'); ?></th>
                    <th class="wc-shipping-zone-method-description"><?php esc_html_e('Description', 'woocommerce'); ?></th>
                </tr>
            </thead>
            <tbody class="wc-shipping-zone-method-rows">
                <?php if (empty($methods)): ?>
                    <tr><td colspan="4" style="text-align:center;"><?php esc_html_e('No shipping methods configured.', 'woocommerce'); ?></td></tr>
                <?php else: foreach ($methods as $method): ?>
                    <tr data-id="<?php echo esc_attr($method->get_instance_id()); ?>">
                        <td class="wc-shipping-zone-method-sort" width="1%"><span class="wc-shipping-zone-method-sort-handle"></span></td>
                        <td class="wc-shipping-zone-method-title" width="25%"><?php echo esc_html($method->get_title()); ?></td>
                        <td class="wc-shipping-zone-method-enabled" width="1%">
                            <span class="woocommerce-input-toggle woocommerce-input-toggle--<?php echo $method->enabled === 'yes' ? 'enabled' : 'disabled'; ?>">
                                <?php echo $method->enabled === 'yes' ? '1' : '0'; ?>
                            </span>
                        </td>
                        <td class="wc-shipping-zone-method-description"><?php echo wp_kses_post(wpautop($method->get_method_description())); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php
        wp_send_json_success(array('html' => ob_get_clean(), 'zone_id' => $zone_id));
    }
    
    public function ajax_run_schedules_now() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $this->check_and_apply_schedules();
        wp_send_json_success(array(
            'message' => __('Schedules checked and applied', 'zone-shipping-toggle'),
            'remaining_schedules' => count(get_option('zst_shipping_schedules', array()))
        ));
    }
    
    public function ajax_clear_schedule_history() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        delete_option('zst_shipping_schedule_history');
        wp_send_json_success(array('message' => __('History cleared successfully', 'zone-shipping-toggle')));
    }
    
    public function ajax_check_due_schedules() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $applied_count = $this->check_and_apply_schedules();
        
        global $wpdb;
        $table_name = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        $results = $wpdb->get_results("SELECT instance_id, zone_id, is_enabled FROM {$table_name}", ARRAY_A);
        
        $states = array();
        foreach ($results as $row) {
            $states[$row['instance_id']] = array('enabled' => (int)$row['is_enabled'], 'zone_id' => (int)$row['zone_id']);
        }
        
        wp_send_json_success(array(
            'states' => $states,
            'applied_count' => $applied_count,
            'pending_schedules' => count(get_option('zst_shipping_schedules', array()))
        ));
    }
    
    public function ajax_get_method_schedules() {
        check_ajax_referer('zst_toggle_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied', 'zone-shipping-toggle')));
        }
        
        $zone_id = isset($_POST['zone_id']) ? intval($_POST['zone_id']) : 0;
        $instance_id = isset($_POST['instance_id']) ? intval($_POST['instance_id']) : 0;
        $method_id = isset($_POST['method_id']) ? sanitize_text_field($_POST['method_id']) : '';
        
        $all_schedules = get_option('zst_shipping_schedules', array());
        $filtered_schedules = array_filter($all_schedules, function($s) use ($zone_id, $instance_id, $method_id) {
            return $s['zone_id'] == $zone_id && $s['instance_id'] == $instance_id && $s['method_id'] == $method_id;
        });
        
        wp_send_json_success(array('schedules' => array_values($filtered_schedules)));
    }
    
    private function get_all_schedules() {
        return get_option('zst_shipping_schedules', array());
    }
    
    private function render_history() {
        $history = get_option('zst_shipping_schedule_history', array());
        
        if (empty($history)) {
            echo '<div style="text-align:center;padding:40px;color:#666;">';
            echo '<p style="font-size:48px;margin:0;">📭</p>';
            echo '<p>' . __('No schedule history yet.', 'zone-shipping-toggle') . '</p>';
            echo '</div>';
            return;
        }
        
        $history = array_reverse($history);
        echo '<table class="wp-list-table widefat fixed striped" style="border:1px solid #e5e5e5;">';
        echo '<thead><tr>';
        echo '<th style="width:180px;">' . __('Executed At', 'zone-shipping-toggle') . '</th>';
        echo '<th>' . __('Method', 'zone-shipping-toggle') . '</th>';
        echo '<th style="width:100px;">' . __('Action', 'zone-shipping-toggle') . '</th>';
        echo '<th style="width:150px;">' . __('Scheduled For', 'zone-shipping-toggle') . '</th>';
        echo '<th style="width:80px;">' . __('Status', 'zone-shipping-toggle') . '</th>';
        echo '</tr></thead><tbody>';
        
        foreach ($history as $item) {
            $schedule = $item['schedule'];
            $zone_name = WC_Shipping_Zones::get_zone($schedule['zone_id'])->get_zone_name();
            $action_class = $schedule['action'] === 'enable' ? 'zst-status-enabled' : 'zst-status-disabled';
            $result_class = $item['result'] === 'success' ? 'zst-status-enabled' : 'zst-status-disabled';
            
            echo '<tr>';
            echo '<td><strong>' . esc_html($item['executed_datetime']) . '</strong></td>';
            echo '<td><div><strong>' . esc_html($schedule['method_id']) . '</strong></div><div style="font-size:12px;color:#666;">Zone: ' . esc_html($zone_name) . '</div></td>';
            echo '<td><span class="zst-status-badge ' . $action_class . '">' . ucfirst($schedule['action']) . '</span></td>';
            echo '<td>' . esc_html($schedule['date'] . ' ' . $schedule['time']) . '</td>';
            echo '<td><span class="zst-status-badge ' . $result_class . '">' . ucfirst($item['result']) . '</span></td>';
            echo '</tr>';
        }
        
        echo '</tbody></table>';
    }
    
    public function check_and_apply_schedules() {
        $schedules = get_option('zst_shipping_schedules', array());
        $current_datetime = current_time('Y-m-d H:i');
        $applied = array();
        $history = get_option('zst_shipping_schedule_history', array());
        
        global $wpdb;
        $table_name = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        
        foreach ($schedules as $key => $schedule) {
            if ($schedule['date'] . ' ' . $schedule['time'] <= $current_datetime) {
                $enabled = $schedule['action'] === 'enable' ? 1 : 0;
                
                $result = $wpdb->update($table_name, array('is_enabled' => $enabled), array('instance_id' => $schedule['instance_id']), array('%d'), array('%d'));
                
                $option_key = 'woocommerce_' . $schedule['method_id'] . '_' . $schedule['instance_id'] . '_settings';
                $settings = get_option($option_key, array());
                if (!is_array($settings)) $settings = array();
                $settings['enabled'] = $enabled ? 'yes' : 'no';
                update_option($option_key, $settings);
                
                delete_transient('wc_shipping_method_count');
                wp_cache_delete('shipping_zones', 'woocommerce');
                wp_cache_flush();
                if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients();
                WC_Cache_Helper::invalidate_cache_group('shipping_zones');
                WC_Cache_Helper::get_transient_version('shipping', true);
                
                $history[] = array(
                    'schedule' => $schedule,
                    'executed_at' => current_time('mysql'),
                    'executed_datetime' => current_time('Y-m-d H:i:s'),
                    'result' => $result !== false ? 'success' : 'failed'
                );
                
                $applied[] = $key;
            }
        }
        
        if (!empty($applied)) {
            foreach ($applied as $key) unset($schedules[$key]);
            update_option('zst_shipping_schedules', array_values($schedules));
        }
        
        if (count($history) > 50) $history = array_slice($history, -50);
        update_option('zst_shipping_schedule_history', $history);
        
        return count($applied);
    }
}

// Initialize plugin
WC_Zone_Shipping_Toggle::get_instance();