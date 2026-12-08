<?php
/*
Plugin Name: Time Tracker
Description: Biweekly time and PTO tracking form with Timesheet CPT creation.
Version: 1.0
Author: Ted Hattemer
*/
require_once __DIR__ . '/vendor/dompdf/autoload.inc.php';
use Dompdf\Dompdf;
require_once __DIR__ . '/includes/tt-audit-log.php';

// Employees are WordPress users. (An unused "employee" post type used to be registered
// here; it was removed. Any old employee posts stay in the database, just hidden.)
register_activation_hook(__FILE__,'tt_activation');
function tt_activation(){
    tt_register_timesheet_cpt();
    tt_audit_install();
    flush_rewrite_rules();
}
register_deactivation_hook(__FILE__,'tt_deactivation');
function tt_deactivation(){
    flush_rewrite_rules();
}

// Register Timesheet CPT
function tt_register_timesheet_cpt(){
    register_post_type('timesheet', [
        'labels'=>['name'=>'Timesheets','singular_name'=>'Timesheet'],
        'public'=>true,'has_archive'=>true,
        // Timesheets hold employee PII; keep them out of site search results.
        'exclude_from_search'=>true,
        'rewrite'=>['slug'=>'timesheets'],
        'supports'=>['title','editor'],
    ]);
}
add_action('init','tt_register_timesheet_cpt');

// Enqueue scripts and styles
add_action('wp_enqueue_scripts','oac_time_tracker_enqueue_assets');
function oac_time_tracker_enqueue_assets(){
    $tt_css = plugin_dir_path(__FILE__) . 'css/time-tracker.css';
    wp_enqueue_style('oac-time-tracker-css', plugin_dir_url(__FILE__).'css/time-tracker.css', [], file_exists($tt_css) ? filemtime($tt_css) : null);
    wp_enqueue_style('oac-time-tracker-print', plugin_dir_url(__FILE__).'css/print.css', [], null, 'print');
    $tt_js = plugin_dir_path(__FILE__) . 'js/tt-time-tracker.js';
    wp_enqueue_script('tt-time-tracker', plugin_dir_url(__FILE__).'js/tt-time-tracker.js', ['jquery'], file_exists($tt_js) ? filemtime($tt_js) : '1.1.1', true);
    wp_localize_script('tt-time-tracker','TT_AJAX',[
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('tt_ajax_nonce'),
        // Time In/Out pairs per day. Managers/admins always see all of them; employees
        // start with shifts_default and use "+ Add shifts" for the rest.
        'shifts'         => TT_SHIFTS,
        'shifts_default' => TT_SHIFTS_DEFAULT,
        'show_all_shifts'=> tt_user_can_choose_employee(),
        'leave_max'      => TT_LEAVE_MAX, // vacation/sick/personal: 0.1-hour steps up to this
        'week_hours'     => TT_WEEK_HOURS, // hours a week before the rest is comp time
    ]);
}

// Shortcode for form
add_shortcode('time_tracker_form','oac_time_tracker_shortcode');
function oac_time_tracker_shortcode(){
    // Avoid page cache serving a logged-in version to logged-out users
    if(!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    if(!defined('DONOTCACHEDB')) define('DONOTCACHEDB', true);
    if(!defined('DONOTMINIFY')) define('DONOTMINIFY', true);
    nocache_headers();

    if(!is_user_logged_in()){
        $login_url = wp_login_url(get_permalink());
        return '<p><strong>Please log in to fill out your timesheet.</strong> <a href="'.esc_url($login_url).'">Log in</a></p>';
    }


    // Employee dropdown (admins and managers only). Admins see every non-admin
    // account; managers see only the employees assigned to them. Both also get
    // themselves (listed first) so they can fill in their own sheet.
    $tt_user = wp_get_current_user();
    $tt_emp_name = ($tt_user && $tt_user->exists()) ? $tt_user->display_name : '';
    $tt_emp_uid  = ($tt_user && $tt_user->exists()) ? $tt_user->ID : 0;
    $tt_can_choose_emp = tt_user_can_choose_employee();
    $emps = [];
    if($tt_can_choose_emp){
        $emp_args = ['orderby'=>'display_name', 'order'=>'ASC', 'number'=>999, 'exclude'=>[$tt_emp_uid]];
        if(current_user_can('manage_options')){
            $emp_args['role__not_in'] = ['administrator'];
        } else {
            $emp_args['meta_key']   = 'tt_manager_user_id';
            $emp_args['meta_value'] = $tt_emp_uid;
        }
        $emps = array_merge([$tt_user], get_users($emp_args));
    }
    ob_start(); ?>
    <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="POST">
        <?php wp_nonce_field('tt_submit_timesheet','tt_nonce'); ?>
        <input type="hidden" name="action" value="submit_timesheet">
        <input type="hidden" name="timesheet_id" id="tt-timesheet-id" value="">
        <!-- Carries the selected employee's WP user ID so the submission handler
             can store the correct employee_user_id even on admin overrides. -->
        <input type="hidden" name="employee_user_id_override" id="tt-employee-uid-override" value="">
    <div id="tt-container">
      <?php echo tt_render_nav_bar('entry'); ?>
      <div id="print-container">
        <div class="print-header">
          <h4>Biweekly Employee Timesheet</h4>
          <p>Ohio Arts Council | 30 E Broad Street, Floor 33, Columbus, OH 43215</p>
          <p><strong>Employee:</strong> <span id="print-employee"></span>
             &nbsp;<strong>Period:</strong> <span id="print-period"></span></p>
        </div>
      <label for="employee-select">Employee:</label>
      <?php if($tt_can_choose_emp): ?>
        <?php /* tt-time-tracker.js syncs the selected data-uid into #tt-employee-uid-override and reloads the sheet. */ ?>
        <select id="employee-select" name="employee">
          <?php foreach($emps as $emp): ?>
            <option value="<?php echo esc_attr($emp->display_name); ?>"
                    data-uid="<?php echo intval($emp->ID); ?>"
                    <?php selected($emp->ID, $tt_emp_uid); ?>>
              <?php echo esc_html($emp->display_name); ?>
            </option>
          <?php endforeach; ?>
        </select>
      <?php else: ?>
        <input type="hidden" name="employee" id="employee-select" value="<?php echo esc_attr($tt_emp_name); ?>">
        <p style="margin-top:0;"><strong><?php echo esc_html($tt_emp_name); ?></strong></p>
      <?php endif; ?>
        <label for="pay-period">Select Pay Period:</label>
        <select id="pay-period" name="pay_period"></select>

<!-- added div for style purposes table not resizing  -->
<div class="tt-table-wrapper">
        <h3>Hours Worked</h3>
        <?php
        // Shifts past TT_SHIFTS_DEFAULT are .tt-shift-extra columns, hidden for employees
        // (.tt-shifts-collapsed) until they press "+ Add shifts" or a loaded sheet uses them.
        // Managers/admins always see every shift. Rows are built in tt-time-tracker.js.
        ?>
        <table id="time-grid" class="widefat<?php echo $tt_can_choose_emp ? '' : ' tt-shifts-collapsed'; ?>">
          <thead><tr>
            <th>Date</th>
            <?php for($n = 1; $n <= TT_SHIFTS; $n++):
                $extra = $n > TT_SHIFTS_DEFAULT ? ' class="tt-shift-extra"' : ''; ?>
              <th<?php echo $extra; ?>>Time In <?php echo $n; ?></th><th<?php echo $extra; ?>>Time Out <?php echo $n; ?></th>
            <?php endfor; ?>
            <th>Total Hours</th>
          </tr></thead>
          <tbody class="time-body"></tbody>
          <?php
            // Comp Time box: calculated (hours over 40 a week), never typed. It sits in the cell
            // just left of Total Hours: the default-shifts cell while the extra shifts are
            // hidden, the extra-shifts cell once they show (CSS picks which). Filled by recalcAll.
            $comp_box = function ($cls) {
                return '<span class="tt-comp-box ' . $cls . '">Comp Time '
                     . '<input type="text" class="tt-comp-earned" value="0.00" readonly tabindex="-1" size="5" '
                     . 'aria-label="Comp Time: hours over ' . TT_WEEK_HOURS . ' in a week, calculated"></span>';
            };
          ?>
          <tfoot><tr>
            <th>Totals</th>
            <th class="tt-comp-cell" colspan="<?php echo 2 * TT_SHIFTS_DEFAULT; ?>"><?php echo $comp_box('tt-comp-when-collapsed'); ?></th>
            <th class="tt-shift-extra tt-comp-cell" colspan="<?php echo 2 * (TT_SHIFTS - TT_SHIFTS_DEFAULT); ?>"><?php echo $comp_box(''); ?></th>
            <th id="total-hours">0</th>
          </tr></tfoot>
        </table>
        <p class="tt-week-summary" id="tt-week-summary">
          Week 1: <strong id="tt-week1">0.00</strong> hrs &middot; Week 2: <strong id="tt-week2">0.00</strong> hrs
          <span class="tt-week-note">(hours worked plus paid leave; time over <?php echo TT_WEEK_HOURS; ?> in a week is Comp Time, and Total Hours stops at <?php echo TT_WEEK_HOURS; ?> a week)</span>
        </p>
        <?php if(!$tt_can_choose_emp && TT_SHIFTS > TT_SHIFTS_DEFAULT): ?>
          <?php
            $first_extra = TT_SHIFTS_DEFAULT + 1;
            $extra_label = $first_extra === TT_SHIFTS ? "shift $first_extra"
                : ($first_extra + 1 === TT_SHIFTS ? "shifts $first_extra &amp; " . TT_SHIFTS : "shifts $first_extra&ndash;" . TT_SHIFTS);
          ?>
          <p class="tt-add-shifts-row"><button type="button" id="tt-add-shifts" class="button">+ Add <?php echo $extra_label; ?></button></p>
        <?php endif; ?>
</div>

<div class="tt-table-wrapper">
        <h3>Paid Time Off</h3>
        <table id="pto-grid" class="widefat">
          <thead><tr>
            <th>Date</th><th>Regular Hours</th><th>Vacation</th>
            <th>Sick Leave</th><th>Personal Leave</th><th>Holiday Leave</th>
            <th>Unpaid Leave</th><th>Comp Time</th><th>Total</th>
          </tr></thead>
          <tbody class="pto-body"></tbody>
          <tfoot><tr>
            <th>Totals</th>
            <th id="tot-reg">0</th><th id="tot-vac">0</th>
            <th id="tot-sick">0</th><th id="tot-pers">0</th>
            <th id="tot-hol">0</th><th id="tot-unp">0</th>
            <th id="tot-ot">0</th><th id="tot-all">0</th>
          </tr></tfoot>
        </table>
</div>
      </div>
    </div>

      <?php /* Status badge + what it means for the employee; filled in by tt-time-tracker.js (ttSetState). */ ?>
      <div id="tt-state" class="tt-state" role="status" aria-live="polite"></div>

      <div class="tt-certify-block" id="tt-certify-block" style="margin-top:20px; padding:14px 16px; border:1px solid #c3c4c7; border-radius:6px; background:#f9f9f9; max-width:900px; margin-left:auto; margin-right:auto;">
        <label style="display:flex; align-items:flex-start; gap:10px; cursor:pointer;">
          <input type="checkbox" name="tt_employee_certify" id="tt-employee-certify" value="1"
                 style="margin-top:3px; width:18px; height:18px; flex-shrink:0;">
          <span>I certify that the hours and leave reported on this timesheet are accurate and complete to the best of my knowledge.</span>
        </label>
        <p id="tt-certify-warning" style="display:none; color:#d63638; margin:8px 0 0; font-size:13px;">
          &#9888; You must check the certification box before submitting.
        </p>
      </div>

      <div class="tt-submit-actions" style="margin-top:16px; display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
        <button type="submit" name="tt_action" value="draft" class="button">Save Draft</button>
        <button type="submit" name="tt_action" value="submit" class="button button-primary" id="tt-submit-btn">Submit to Manager</button>
        <button type="button" id="tt-clear-btn" class="button" style="margin-left:8px;">Clear Form</button>
        <span id="tt-draft-status" style="align-self:center;"></span>
        <a href="<?php echo esc_url(wp_logout_url(get_permalink())); ?>"
           id="tt-logout-btn"
           class="button"
           style="margin-left:auto;"
           onclick="return confirm('Log out of your timesheet session?');">Log Out</a>
      </div>
</form>
<script>
(function(){
  var certify   = document.getElementById('tt-employee-certify');
  var warning   = document.getElementById('tt-certify-warning');
  var submitBtn = document.getElementById('tt-submit-btn');
  // (Locking a submitted/approved sheet, incl. hiding this block, is done by ttSetLocked in tt-time-tracker.js.)

  // Intercept submit click — require checkbox
  if(submitBtn){
    submitBtn.addEventListener('click', function(e){
      if(certify && !certify.checked){
        e.preventDefault();
        if(warning) warning.style.display = '';
        certify.focus();
      }
    });
  }
  if(certify && warning){
    certify.addEventListener('change', function(){
      if(this.checked) warning.style.display = 'none';
    });
  }
})();
</script>
    <?php
    return ob_get_clean();
}

// Handle form submission
add_action('admin_post_submit_timesheet','ttc_handle_submission');
function ttc_handle_submission(){
    if(!is_user_logged_in()){
        wp_die('You must be logged in to submit a timesheet.');
    }

    if(empty($_POST['tt_nonce'])||!wp_verify_nonce($_POST['tt_nonce'],'tt_submit_timesheet')){
        wp_die('Security check failed.');
    }
    $tt_action = sanitize_text_field($_POST['tt_action'] ?? 'submit');
    $start_raw = tt_normalize_period_start(sanitize_text_field($_POST['pay_period'] ?? ''));
    if(!$start_raw) wp_die('Please choose a valid pay period.');
    $start = DateTime::createFromFormat('Y-m-d', $start_raw);
    $end = clone $start; $end->modify('+13 days');

    // Reject impossible times before touching anything (the JS catches these first; this
    // is the backstop). Drafts may have a half-filled pair; a submission may not.
    // Form fields are shifts[day][n][in|out] (see buildGrids in tt-time-tracker.js).
    $posted_shifts = isset($_POST['shifts']) && is_array($_POST['shifts']) ? wp_unslash($_POST['shifts']) : [];
    $day_shifts = [];
    $time_rows = [];
    for($i=0;$i<14;$i++){
        $day_shifts[$i] = tt_clean_shifts($posted_shifts[$i] ?? []);
        $time_rows[$i] = [
            'date'   => (clone $start)->modify("+$i days")->format('Y-m-d'),
            'shifts' => $day_shifts[$i],
        ];
    }
    $time_errors = tt_validate_time_pairs($time_rows, $tt_action !== 'draft');
    if($time_errors){
        wp_die('<p>Please fix these times and try again (use your browser\'s Back button to return to the form):</p><ul><li>'
            .implode('</li><li>', array_map('esc_html', $time_errors)).'</li></ul>', 'Invalid times', ['response' => 400]);
    }

    // Submitting is the employee's signature, so the certification box must be ticked
    // (the JS checks this first; this is the backstop).
    if($tt_action !== 'draft' && empty($_POST['tt_employee_certify'])){
        wp_die('Please check the certification box before submitting (use your browser\'s Back button to return to the form).', 'Certification required', ['response' => 400]);
    }

    // Determine whose timesheet this is. Admins and managers may pick an employee in
    // the dropdown (sent as employee_user_id_override); managers only for their own
    // assigned employees. Everyone else always files for themselves.
    $uid = get_current_user_id();
    $target_uid = $uid;
    $employee_uid_override = intval($_POST['employee_user_id_override'] ?? 0);
    if($employee_uid_override && $employee_uid_override !== $uid && tt_user_can_choose_employee()){
        if(!tt_user_can_file_for($employee_uid_override)){
            wp_die('You are not allowed to submit a timesheet for that employee.', 'Not allowed', ['response' => 403]);
        }
        $target_uid = $employee_uid_override;
    }
    $target_user = get_userdata($target_uid);
    $employee = ($target_user && $target_user->display_name) ? $target_user->display_name : 'EMPLOYEE';
    $title = $end->format('n-j-Y') . '-' . strtoupper(str_replace(' ','-',$employee));

    // One timesheet per employee per pay period. Looked up by the target employee (not
    // the submitter) so on-behalf saves update the employee's sheet instead of duplicating it.
    $existing_id = tt_find_timesheet_for($target_uid, $start_raw, intval($_POST['timesheet_id'] ?? 0));

    // Prevent editing submitted/approved sheets. Checked against the resolved
    // $existing_id (not just a posted timesheet_id) so clearing the form's hidden
    // ID can't be used to overwrite a locked sheet via the pay-period lookup.
    if($existing_id){
        $existing_state = get_post_meta($existing_id,'tt_state',true);
        if(in_array($existing_state, ['submitted','approved'], true)){
            wp_die(
                'This timesheet for this pay period has already been '.esc_html($existing_state).' and is locked. '
                .($existing_state === 'submitted' ? 'Withdraw the submission first if you need to make changes. ' : '')
                .'<a href="'.esc_url(get_permalink($existing_id)).'">View timesheet</a>',
                'Timesheet locked',
                ['response' => 403]
            );
        }
    }

    if($existing_id){
        $post_id = $existing_id;
        wp_update_post(['ID'=>$post_id,'post_title'=>$title,'post_status'=>($tt_action==='draft'?'draft':'publish')]);
    } else {
        $post_id = wp_insert_post(['post_type'=>'timesheet','post_title'=>$title,'post_status'=>($tt_action === 'draft' ? 'draft' : 'publish'),'post_author'=>$target_uid]);
    }

    // Catch insert/update errors before proceeding.
    if(is_wp_error($post_id)) wp_die('Error saving timesheet: ' . $post_id->get_error_message());

    // Ensure ownership is set correctly (used for draft loading and manager inbox queries).
    if($post_id){
        $p = get_post($post_id);
        if($p){
            // Set post_author to the employee being tracked, not necessarily the submitter.
            if(intval($p->post_author) !== $target_uid){
                wp_update_post(['ID'=>$post_id,'post_author'=>$target_uid]);
            }
        }
        update_post_meta($post_id,'employee_user_id', $target_uid);
    }

    // Build tt_data + totals, then generate canonical post_content HTML
    // Store normalized data and authoritative totals for admin edits
    $tt_days = [];
    $start_norm = DateTime::createFromFormat('Y-m-d', $start_raw);
    if(!$start_norm){
        try { $start_norm = new DateTime($start_raw); } catch(Exception $e){ $start_norm = null; }
    }
    $cursor = $start_norm ? clone $start_norm : null;
    for($i=0;$i<14;$i++){
        if($i>0 && $cursor) $cursor->modify('+1 day');
        $date_iso = $cursor ? $cursor->format('Y-m-d') : '';
        $tt_days[$i] = [
            'date'   => $date_iso,
            'shifts' => $day_shifts[$i],
            'vac'  => tt_clean_leave($_POST["vacation_$i"] ?? 0),
            'sick' => tt_clean_leave($_POST["sick_$i"] ?? 0),
            'pers' => tt_clean_leave($_POST["personal_$i"] ?? 0),
            'hol'  => tt_clean_hours($_POST["holiday_$i"] ?? 0),
            'unp'  => tt_clean_hours($_POST["unpaid_$i"] ?? 0),
            // Comp Time. Stored as 'ot' (field overtime_N) from before it was renamed; the agency
            // doesn't pay overtime, extra hours are comp time. Only the labels changed.
            'ot'   => tt_clean_hours($_POST["overtime_$i"] ?? 0),
        ];
    }
    $tt_data = [
        'period_start' => $start_norm ? $start_norm->format('Y-m-d') : '',
        'employee'     => $employee,
        'supervisor'   => sanitize_text_field($_POST['supervisor'] ?? ''),
        'days'         => $tt_days
    ];
    update_post_meta($post_id,'employee_user_id', $target_uid); // use target, not submitter
    $prev_data  = $existing_id ? get_post_meta($post_id,'tt_data',true) : null; // for the audit log
    $prev_state = get_post_meta($post_id,'tt_state',true);
    $new_state = ($tt_action === 'draft' ? ($prev_state==='needs_changes' ? 'needs_changes' : 'draft') : 'submitted');
    update_post_meta($post_id,'tt_state', $new_state);

    // Employee signature: record on submit, clear on draft/needs_changes
    if ( $new_state === 'submitted' ) {
        update_post_meta( $post_id, 'tt_employee_signed',    1 );
        update_post_meta( $post_id, 'tt_employee_signed_at', current_time('mysql', true) ); // UTC
        update_post_meta( $post_id, 'tt_employee_signed_by', $uid );
        // Clear any previous manager signature — the data changed
        delete_post_meta( $post_id, 'tt_manager_signed' );
        delete_post_meta( $post_id, 'tt_manager_signed_at' );
        delete_post_meta( $post_id, 'tt_manager_signed_by' );
    } else {
        // Draft or needs_changes: wipe employee sig so it must be re-certified
        delete_post_meta( $post_id, 'tt_employee_signed' );
        delete_post_meta( $post_id, 'tt_employee_signed_at' );
        delete_post_meta( $post_id, 'tt_employee_signed_by' );
    }
    update_post_meta($post_id,'tt_period_start', $start_raw);
    update_post_meta($post_id,'tt_employee_name', $employee);
    update_post_meta($post_id, 'tt_data', $tt_data);
    $tt_totals = [];
    if (function_exists('tt_calculate_totals')) {
        $tt_totals = tt_calculate_totals($tt_data);
        update_post_meta($post_id, 'tt_totals', $tt_totals);
    }
    $html = tt_build_timesheet_html($tt_data, $tt_totals);
    if($html){
        wp_update_post(['ID'=>$post_id,'post_content'=>$html]);
    }

    // Audit log. A draft re-save with nothing changed isn't worth an entry; a submit always is.
    $audit_created = !$existing_id || !is_array($prev_data);
    $audit_changes = $audit_created ? [] : tt_audit_diff($prev_data, $tt_data);
    if($new_state === 'submitted' || $audit_created || $audit_changes){
        tt_audit_log($new_state === 'submitted' ? 'submitted' : 'draft_saved', $post_id, array_filter([
            'created'   => $audit_created,
            'on_behalf' => $uid !== $target_uid,
            'total'     => tt_audit_total($tt_totals),
            'changes'   => $audit_changes,
        ], function($v){ return $v !== false && $v !== []; }), $target_uid);
    }

    // Let the employee's manager know there's a sheet to approve.
    if($new_state === 'submitted' && $prev_state !== 'submitted'){
        tt_notify_manager_submitted($post_id, $target_uid);
    }

    if($tt_action === 'draft'){
        $ref = wp_get_referer();
        if(!$ref) $ref = home_url('/');
        $ref = add_query_arg(['pay_period'=>$start_raw,'timesheet_id'=>$post_id], $ref);
        wp_safe_redirect($ref);
        exit;
    }

    wp_safe_redirect(get_permalink($post_id));
    exit;
}


// Browser-side "download PDF" button — only needed on single timesheet pages.
function myplugin_enqueue_pdf_scripts() {
  if ( ! is_singular('timesheet') ) return;
  $post_id = get_queried_object_id();
  // The download handler checks this too; no point offering a link that will be refused.
  if ( ! $post_id || ! tt_user_can_view_timesheet($post_id) ) return;

  // The theme's PDF button now downloads the server-built (Dompdf) PDF; see tt_build_pdf_html().
  // Versioned by file time so it caches but updates on deploy.
  $pdf_js = plugin_dir_path(__FILE__) . 'js/pdf-print.js';
  wp_enqueue_script(
    'myplugin-pdf-print',
    plugin_dir_url(__FILE__) . 'js/pdf-print.js',
    [],
    file_exists($pdf_js) ? filemtime($pdf_js) : null,
    true
  );

  wp_localize_script(
    'myplugin-pdf-print',
    'MyPluginPDF',
    [ 'url' => tt_pdf_url($post_id) ]
  );
}
add_action( 'wp_enqueue_scripts', 'myplugin_enqueue_pdf_scripts' );




// ==== Admin edit support: normalized data + server-side totals ====

// 1) Register meta for raw data (tt_data) and computed totals (tt_totals)
add_action('init', function () {
    register_post_meta('timesheet', 'tt_data', [
        'type'         => 'object',
        'single'       => true,
        'show_in_rest' => true,
        'auth_callback'=> function(){ return current_user_can('edit_posts'); },
    ]);
    register_post_meta('timesheet', 'tt_totals', [
        'type'         => 'object',
        'single'       => true,
        'show_in_rest' => true,
        'auth_callback'=> function(){ return current_user_can('edit_posts'); },
    ]);
    // Signature meta fields
    foreach ( ['tt_employee_signed','tt_manager_signed'] as $key ) {
        register_post_meta('timesheet', $key, [
            'type'         => 'boolean',
            'single'       => true,
            'show_in_rest' => false,
        ]);
    }
    foreach ( ['tt_employee_signed_at','tt_manager_signed_at'] as $key ) {
        register_post_meta('timesheet', $key, [
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => false,
        ]);
    }
    foreach ( ['tt_employee_signed_by','tt_manager_signed_by'] as $key ) {
        register_post_meta('timesheet', $key, [
            'type'         => 'integer',
            'single'       => true,
            'show_in_rest' => false,
        ]);
    }
});

// 2) Metabox with editable grid (admin)
add_action('add_meta_boxes', function () {
    add_meta_box(
        'tt_timesheet_editor',
        __('Timesheet (Admin Editor)', 'oac'),
        'tt_render_timesheet_metabox',
        'timesheet',
        'normal',
        'high'
    );
});

function tt_render_timesheet_metabox(\WP_Post $post) {
    wp_nonce_field('tt_save_timesheet','tt_nonce');

    $data = get_post_meta($post->ID, 'tt_data', true);
    if (!is_array($data) || empty($data['days'])) { $data = tt_seed_data_if_missing($post->ID); if (!is_array($data)) $data = []; }
    $days = isset($data['days']) && is_array($data['days']) ? $data['days'] : [];

    echo '<div id="tt-admin-metabox" class="tt-admin-box">';
    echo '<p class="description">'.esc_html__('Edit user-submitted hours and PTO. Totals preview updates live; final totals are recalculated on Save.', 'oac').'</p>';

    $shift_heads = '';
    for ($n = 1; $n <= TT_SHIFTS; $n++) {
        $shift_heads .= '<th>'.esc_html(sprintf(__('In %d','oac'), $n)).'</th><th>'.esc_html(sprintf(__('Out %d','oac'), $n)).'</th>';
    }
    echo '<table class="widefat striped" id="tt-admin-grid"><thead><tr>
            <th>'.esc_html__('Date','oac').'</th>
            '.$shift_heads.'
            <th>'.esc_html__('Vacation','oac').'</th>
            <th>'.esc_html__('Sick','oac').'</th>
            <th>'.esc_html__('Personal','oac').'</th>
            <th>'.esc_html__('Holiday','oac').'</th>
            <th>'.esc_html__('Unpaid','oac').'</th>
            <th>'.esc_html__('Comp Time','oac').'</th>
            <th>'.esc_html__('Daily Total (preview)','oac').'</th>
          </tr></thead><tbody>';

    for ($i=0; $i<14; $i++) {
        $row = $days[$i] ?? [];
        $v = function($k) use ($row){ return esc_attr($row[$k] ?? ''); };
        echo '<tr class="tt-row">';
        echo '<td><input class="tt-date" type="date" name="tt_data[days]['.$i.'][date]" value="'.$v('date').'" readonly title="'.esc_attr__('Dates follow the Period Start','oac').'" /></td>';
        foreach (tt_clean_shifts($row['shifts'] ?? []) as $n => $s) {
            $base = 'tt_data[days]['.$i.'][shifts]['.$n.']';
            echo '<td><input class="tt-in"  data-shift="'.($n + 1).'" type="time" name="'.$base.'[in]"  value="'.esc_attr($s['in']).'"  /></td>';
            echo '<td><input class="tt-out" data-shift="'.($n + 1).'" type="time" name="'.$base.'[out]" value="'.esc_attr($s['out']).'" /></td>';
        }
        $leave = 'type="number" step="0.1" min="0" max="'.TT_LEAVE_MAX.'" inputmode="decimal"';
        echo '<td><input class="tt-vac"  '.$leave.' name="tt_data[days]['.$i.'][vac]"  value="'.$v('vac').'"  /></td>';
        echo '<td><input class="tt-sick" '.$leave.' name="tt_data[days]['.$i.'][sick]" value="'.$v('sick').'" /></td>';
        echo '<td><input class="tt-pers" '.$leave.' name="tt_data[days]['.$i.'][pers]" value="'.$v('pers').'" /></td>';
        echo '<td><input class="tt-hol"  type="number" step="0.5" min="0" name="tt_data[days]['.$i.'][hol]"  value="'.$v('hol').'"  /></td>';
        echo '<td><input class="tt-unp"  type="number" step="0.5" min="0" name="tt_data[days]['.$i.'][unp]"  value="'.$v('unp').'"  /></td>';
        echo '<td><input class="tt-ot"   type="number" step="0.5" min="0" name="tt_data[days]['.$i.'][ot]"   value="'.$v('ot').'"   /></td>';
        echo '<td class="tt-daily-total">0</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';

    // Ancillary fields
    echo '<div class="tt-flex">';
    echo '<p><label>'.esc_html__('Period Start','oac').' <input type="date" name="tt_data[period_start]" value="' . esc_attr($data['period_start'] ?? '') . '"></label><br><span class="description">'.esc_html__('Moved to the Sunday that starts the pay period; day dates follow it.','oac').'</span></p>';
    echo '<p><label>'.esc_html__('Employee','oac').' <input type="text" value="' . esc_attr($data['employee'] ?? '') . '" readonly></label></p>';
    echo '<p><label>'.esc_html__('Supervisor','oac').' <input type="text" name="tt_data[supervisor]" value="' . esc_attr($data['supervisor'] ?? '') . '"></label></p>';
    echo '</div>';

    // Totals preview area
    echo '<h4>'.esc_html__('Totals Preview','oac').'</h4>';
    echo '<table class="widefat" id="tt-totals-preview"><tbody>';
    echo '<tr><th>'.esc_html__('Regular','oac').'</th><td class="tt-total-reg">0</td></tr>';
    echo '<tr><th>'.esc_html__('Vacation','oac').'</th><td class="tt-total-vac">0</td></tr>';
    echo '<tr><th>'.esc_html__('Sick','oac').'</th><td class="tt-total-sick">0</td></tr>';
    echo '<tr><th>'.esc_html__('Personal','oac').'</th><td class="tt-total-pers">0</td></tr>';
    echo '<tr><th>'.esc_html__('Holiday','oac').'</th><td class="tt-total-hol">0</td></tr>';
    echo '<tr><th>'.esc_html__('Unpaid','oac').'</th><td class="tt-total-unp">0</td></tr>';
    echo '<tr><th>'.esc_html__('Comp Time','oac').'</th><td class="tt-total-ot">0</td></tr>';
    echo '<tr><th>'.esc_html__('Grand Total','oac').'</th><td class="tt-total-grand">0</td></tr>';
    echo '<tr><th>'.esc_html__('Comp Time Earned','oac').'</th><td class="tt-total-comp">0</td></tr>';
    echo '<tr><td colspan="2" class="description">'.esc_html(sprintf(__('Hours over %d in a week (days 1–7, days 8–14), paid leave included, are comp time earned; they come out of Regular and the Grand Total.','oac'), TT_WEEK_HOURS)).'</td></tr>';
    echo '</tbody></table>';

    // Signature status (read-only in admin)
    $emp_signed    = get_post_meta( $post->ID, 'tt_employee_signed',    true );
    $emp_signed_at = get_post_meta( $post->ID, 'tt_employee_signed_at', true );
    $emp_signed_by = intval( get_post_meta( $post->ID, 'tt_employee_signed_by', true ) );
    $mgr_signed    = get_post_meta( $post->ID, 'tt_manager_signed',    true );
    $mgr_signed_at = get_post_meta( $post->ID, 'tt_manager_signed_at', true );
    $mgr_signed_by = intval( get_post_meta( $post->ID, 'tt_manager_signed_by', true ) );

    $fmt_sig = function( $signed, $signed_by, $signed_at, $flag = '' ) {
        if ( $signed && $signed_by ) {
            $u  = get_userdata( $signed_by );
            $dt = DateTime::createFromFormat( 'Y-m-d H:i:s', $signed_at, new DateTimeZone('UTC') );
            if ( $dt ) $dt->setTimezone( new DateTimeZone('America/New_York') );
            $when = $dt ? $dt->format( 'M j, Y \a\t g:i A T' ) : esc_html( $signed_at );
            return '<span style="color:#006622;">&#10003; ' . esc_html( $u ? $u->display_name : "User #$signed_by" ) . ' &mdash; ' . esc_html( $when ) . '</span>'
                . ( $flag ? tt_signoff_flag_html( $flag ) : '' );
        }
        return '<span style="color:#999; font-style:italic;">Not yet signed</span>';
    };
    $flags    = tt_signoff_flags( $post->ID );
    $emp_flag = $flags['on_behalf'] ? 'Filed on behalf of ' . tt_user_display_name( $flags['employee'], 'the employee' ) : '';
    $mgr_flag = $flags['self_approved'] ? 'Self-approved' : ( $flags['same_person'] ? 'Filed and approved by same person' : '' );

    echo '<h4>' . esc_html__( 'Signatures', 'oac' ) . '</h4>';
    echo '<table class="widefat" id="tt-signatures-admin"><tbody>';
    echo '<tr><th style="width:140px;">' . esc_html__( 'Employee', 'oac' ) . '</th><td>' . $fmt_sig( $emp_signed, $emp_signed_by, $emp_signed_at, $emp_flag ) . '</td></tr>';
    echo '<tr><th>' . esc_html__( 'Manager', 'oac' ) . '</th><td>' . $fmt_sig( $mgr_signed, $mgr_signed_by, $mgr_signed_at, $mgr_flag ) . '</td></tr>';
    echo '</tbody></table>';
    echo '<p class="description" style="margin-top:6px;">' . esc_html__( 'Signatures are recorded automatically when an employee submits or a manager approves. They clear if the timesheet is sent back for changes.', 'oac' ) . '</p>';

    // Editing hours on a submitted/approved sheet sends it back to the employee (see save handler).
    $state = get_post_meta( $post->ID, 'tt_state', true );
    echo '<h4>' . esc_html__( 'Note to employee', 'oac' ) . '</h4>';
    if ( in_array( $state, ['submitted', 'approved'], true ) ) {
        echo '<p class="description" style="color:#b32d2e;">' . esc_html__( 'This timesheet is signed. If you change the hours or period and save, it goes back to the employee as Needs Changes, both signatures are cleared, and the employee must resubmit.', 'oac' ) . '</p>';
        if ( $state === 'approved' && tt_is_payroll_locked( $post->ID ) ) {
            echo '<p class="description" style="color:#b32d2e;"><strong>' . esc_html__( 'Past the payroll lock:', 'oac' ) . '</strong> ' . esc_html__( 'this pay period ended more than 7 days ago and payroll has likely already used this timesheet. Coordinate any correction with payroll.', 'oac' ) . '</p>';
        }
    }
    echo '<textarea name="tt_admin_changes_note" rows="2" style="width:100%;" placeholder="' . esc_attr__( 'Optional: explain what you changed. Shown to the employee when the sheet is sent back.', 'oac' ) . '"></textarea>';

    echo '</div>'; // end metabox
}

// 3) Save handler that recalculates authoritative totals in PHP
add_action('save_post_timesheet', function ($post_id) {
    // Prevent recursion when we call wp_update_post() inside this hook.
    static $ttc_in_progress = false;
    if ($ttc_in_progress) return;

    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('edit_post', $post_id)) return;
    if (!isset($_POST['tt_nonce']) || !wp_verify_nonce($_POST['tt_nonce'], 'tt_save_timesheet')) return;

    $data_in = isset($_POST['tt_data']) ? wp_unslash($_POST['tt_data']) : [];
    $clean   = tt_sanitize_timesheet($data_in);
    // No overnight shifts: if any Out isn't after its In, keep the saved hours unchanged.
    if (tt_validate_time_pairs($clean['days'])) {
        $GLOBALS['tt_save_notices'][] = 'invalid_times';
        return;
    }
    $old     = get_post_meta($post_id, 'tt_data', true);
    $old     = is_array($old) ? tt_sanitize_timesheet($old) : null;

    // Employee is whoever owns the sheet, not free text.
    $owner      = intval(get_post_meta($post_id, 'employee_user_id', true)) ?: intval(get_post_field('post_author', $post_id));
    $owner_user = $owner ? get_userdata($owner) : null;
    if ($owner_user) {
        $clean['employee'] = $owner_user->display_name;
    } elseif ($old) {
        $clean['employee'] = $old['employee'];
    }

    // Period start: normalize to a Sunday, and refuse a move onto a period this
    // employee already has a sheet for (that would create a duplicate).
    $old_start = get_post_meta($post_id, 'tt_period_start', true) ?: ($old['period_start'] ?? '');
    $new_start = tt_normalize_period_start($clean['period_start']) ?: $old_start;
    if ($new_start !== $old_start && $owner && tt_find_timesheet_for($owner, $new_start)) {
        $new_start = $old_start;
        $GLOBALS['tt_save_notices'][] = 'period_conflict';
    }
    $clean['period_start'] = $new_start;
    // Day dates always follow the period start (as on the front-end form).
    if ($new_start) {
        $d = new DateTime($new_start);
        for ($i = 0; $i < 14; $i++) {
            $clean['days'][$i]['date'] = $d->format('Y-m-d');
            $d->modify('+1 day');
        }
    }

    // Did anything the employee certified (period or hours) change? Day dates are left out
    // since they're derived from the period (older sheets may have stored them differently).
    $hours_only = function ($days) {
        return array_map(function ($row) { unset($row['date']); return $row; }, $days);
    };
    $changed = !$old || $new_start !== $old_start || $hours_only($old['days']) != $hours_only($clean['days']);

    $totals = tt_calculate_totals($clean);
    $old_totals = get_post_meta($post_id, 'tt_totals', true); // for the audit log
    update_post_meta($post_id, 'tt_data',   $clean);
    update_post_meta($post_id, 'tt_totals', $totals);
    update_post_meta($post_id, 'tt_employee_name', $clean['employee']);
    if ($new_start) update_post_meta($post_id, 'tt_period_start', $new_start);

    // Edits to a submitted/approved sheet invalidate both signatures: send it back so the
    // employee reviews and re-certifies (same rule as a manager's Request Changes).
    $state = get_post_meta($post_id, 'tt_state', true);
    $was_approved = ($state === 'approved');
    $admin_note = sanitize_textarea_field(wp_unslash($_POST['tt_admin_changes_note'] ?? ''));
    if ($changed && in_array($state, ['submitted', 'approved'], true)) {
        update_post_meta($post_id, 'tt_state', 'needs_changes');
        foreach (['tt_employee_signed','tt_employee_signed_at','tt_employee_signed_by','tt_manager_signed','tt_manager_signed_at','tt_manager_signed_by'] as $k) {
            delete_post_meta($post_id, $k);
        }
        $state = 'needs_changes';
        if ($admin_note === '') $admin_note = 'Your timesheet was edited by an administrator. Please review the changes and resubmit.';
        $GLOBALS['tt_save_notices'][] = 'reopened';
        $reopened = true;
    }
    if ($state === 'needs_changes' && $admin_note !== '') {
        update_post_meta($post_id, 'tt_changes_note', $admin_note);
        update_post_meta($post_id, 'tt_changes_requested_by', get_current_user_id());
        update_post_meta($post_id, 'tt_changes_requested_at', current_time('mysql', true)); // UTC
    }
    // Audit log: every changed cell (and supervisor), any period move, and whether it reopened.
    $audit_changes = tt_audit_diff($old, $clean);
    // (A note added without changing hours still reaches the employee, so it's logged too.)
    if ($audit_changes || $new_start !== $old_start || ($state === 'needs_changes' && $admin_note !== '')) {
        tt_audit_log('admin_edited', $post_id, array_filter([
            'changes'     => $audit_changes,
            'period_from' => $new_start !== $old_start ? $old_start : '',
            'period_to'   => $new_start !== $old_start ? $new_start : '',
            'total_from'  => tt_audit_total($old_totals),
            'total_to'    => tt_audit_total($totals),
            'reopened'    => !empty($reopened),
            'note'        => $admin_note,
        ], function ($v) { return $v !== '' && $v !== [] && $v !== false; }));
    }
    if (!empty($reopened)) {
        tt_notify_employee_changes_requested($post_id, $admin_note, $was_approved);
        if ($was_approved) tt_notify_approval_watchers_withdrawn($post_id, $admin_note);
    }

    // Keep the front-end view + PDF source in sync with admin edits by regenerating
    // the canonical HTML table in post_content from tt_data + calculated totals, and
    // the title (end date + employee) in case the period moved.
    $update = ['ID' => $post_id];
    $html = tt_build_timesheet_html($clean, $totals);
    if ($html) $update['post_content'] = $html;
    if ($new_start) {
        $end = (new DateTime($new_start))->modify('+13 days');
        $update['post_title'] = $end->format('n-j-Y') . '-' . strtoupper(str_replace(' ', '-', $clean['employee'] ?: 'EMPLOYEE'));
    }
    if (count($update) > 1) {
        $ttc_in_progress = true;
        wp_update_post($update);
        $ttc_in_progress = false;
    }
});

// Tell the editor what the save did (reopened for the employee / period change refused).
add_filter('redirect_post_location', function ($location) {
    if (empty($GLOBALS['tt_save_notices'])) return $location;
    return add_query_arg('tt_notice', implode(',', array_unique($GLOBALS['tt_save_notices'])), $location);
});
add_action('admin_notices', function () {
    if (empty($_GET['tt_notice']) || get_post_type(intval($_GET['post'] ?? 0)) !== 'timesheet') return;
    $codes = explode(',', sanitize_text_field(wp_unslash($_GET['tt_notice'])));
    if (in_array('reopened', $codes, true)) {
        echo '<div class="notice notice-warning is-dismissible"><p>The hours changed on a submitted/approved timesheet, so it was sent back to the employee as <strong>Needs Changes</strong> and both signatures were cleared. They need to review and resubmit it, then the manager approves it again.</p></div>';
    }
    if (in_array('invalid_times', $codes, true)) {
        echo '<div class="notice notice-error is-dismissible"><p>Your changes to the timesheet hours were <strong>not</strong> saved: every Time Out must be later than its Time In (overnight shifts aren\'t allowed), and a day\'s shifts can\'t overlap. Re-enter the changes and update again.</p></div>';
    }
    if (in_array('period_conflict', $codes, true)) {
        echo '<div class="notice notice-error is-dismissible"><p>The period start was <strong>not</strong> changed: this employee already has a timesheet for that pay period. Edit that timesheet instead.</p></div>';
    }
});

/**
 * Who signed a timesheet compared with whose sheet it is, so the record shows it plainly:
 * - on_behalf:     someone other than the employee submitted it (e.g. their manager filled it in)
 * - self_approved: the approver is the employee on the sheet
 * - same_person:   the person who submitted it on the employee's behalf also approved it
 */
function tt_signoff_flags($post_id) {
    $employee = tt_timesheet_employee_id($post_id);
    $emp_by   = get_post_meta($post_id, 'tt_employee_signed', true) ? intval(get_post_meta($post_id, 'tt_employee_signed_by', true)) : 0;
    $mgr_by   = get_post_meta($post_id, 'tt_manager_signed', true)  ? intval(get_post_meta($post_id, 'tt_manager_signed_by', true))  : 0;
    $on_behalf     = $emp_by && $employee && $emp_by !== $employee;
    $self_approved = $mgr_by && $employee && $mgr_by === $employee;
    return [
        'employee'      => $employee,
        'on_behalf'     => $on_behalf,
        'self_approved' => $self_approved,
        'same_person'   => $on_behalf && $mgr_by && $mgr_by === $emp_by,
    ];
}

/** Amber label used to flag an unusual sign-off. */
function tt_signoff_flag_html($text) {
    return ' <span style="display:inline-block; margin-left:4px; padding:1px 6px; border-radius:3px; background:#fcf0e3; color:#8a4b00; font-size:11px; font-weight:600;">' . esc_html($text) . '</span>';
}

/**
 * Build the signature block HTML for a timesheet.
 * Used by the front-end view, the content filter, and the PDF generator.
 *
 * @param int    $post_id   Timesheet post ID.
 * @param bool   $for_pdf   When true, omits interactive elements.
 * @return string HTML fragment.
 */
function tt_build_signature_block( $post_id, $for_pdf = false ) {
    $emp_signed    = get_post_meta( $post_id, 'tt_employee_signed',    true );
    $emp_signed_at = get_post_meta( $post_id, 'tt_employee_signed_at', true );
    $emp_signed_by = intval( get_post_meta( $post_id, 'tt_employee_signed_by', true ) );
    $mgr_signed    = get_post_meta( $post_id, 'tt_manager_signed',    true );
    $mgr_signed_at = get_post_meta( $post_id, 'tt_manager_signed_at', true );
    $mgr_signed_by = intval( get_post_meta( $post_id, 'tt_manager_signed_by', true ) );

    $fmt_dt = function( $mysql_dt ) {
        if ( ! $mysql_dt ) return '';
        $dt = DateTime::createFromFormat( 'Y-m-d H:i:s', $mysql_dt, new DateTimeZone('UTC') );
        if ( $dt ) $dt->setTimezone( new DateTimeZone('America/New_York') );
        return $dt ? $dt->format( 'M j, Y \a\t g:i A T' ) : esc_html( $mysql_dt );
    };
    $user_name = function( $uid ) {
        if ( ! $uid ) return '';
        $u = get_userdata( $uid );
        return $u ? esc_html( $u->display_name ) : "User #$uid";
    };

    $flags = tt_signoff_flags( $post_id );
    // The PDF uses Helvetica (a core PDF font), which has no ✓ glyph; green text says "signed" there.
    $check = $for_pdf ? '' : '&#10003; ';

    $emp_row = '';
    if ( $emp_signed && $emp_signed_by ) {
        $emp_who  = $user_name( $emp_signed_by );
        $emp_cert = 'I certify that the hours and leave reported are accurate and complete.';
        if ( $flags['on_behalf'] ) {
            $emp_who .= ' <span style="color:#555;">on behalf of ' . $user_name( $flags['employee'] ) . '</span>'
                . tt_signoff_flag_html( 'Filed on behalf' );
            $emp_cert = 'Submitted on the employee\'s behalf by ' . $user_name( $emp_signed_by ) . '. ' . $emp_cert;
        }
        $emp_row = '<tr style="color:#006622;">'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-weight:600; white-space:nowrap;">' . $check . 'Employee</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd;">' . $emp_who . '</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd;">' . esc_html( $fmt_dt( $emp_signed_at ) ) . '</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-size:11px; color:#555;">' . $emp_cert . '</td>'
            . '</tr>';
    } else {
        $emp_row = '<tr style="color:#999;">'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-weight:600;">Employee</td>'
            . '<td colspan="3" style="padding:10px 14px; border:1px solid #ddd; font-style:italic;">Not yet signed</td>'
            . '</tr>';
    }

    $mgr_row = '';
    if ( $mgr_signed && $mgr_signed_by ) {
        $mgr_who  = $user_name( $mgr_signed_by );
        $mgr_cert = 'I have reviewed and approve this timesheet.';
        if ( $flags['self_approved'] ) {
            $mgr_who .= tt_signoff_flag_html( 'Self-approved' );
            $mgr_cert = 'Self-approval: the approver is the employee on this timesheet. ' . $mgr_cert;
        } elseif ( $flags['same_person'] ) {
            $mgr_who .= tt_signoff_flag_html( 'Filed and approved by same person' );
            $mgr_cert = 'The approver also submitted this timesheet on the employee\'s behalf. ' . $mgr_cert;
        }
        $mgr_row = '<tr style="color:#006622;">'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-weight:600; white-space:nowrap;">' . $check . 'Manager</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd;">' . $mgr_who . '</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd;">' . esc_html( $fmt_dt( $mgr_signed_at ) ) . '</td>'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-size:11px; color:#555;">' . $mgr_cert . '</td>'
            . '</tr>';
    } else {
        $mgr_row = '<tr style="color:#999;">'
            . '<td style="padding:10px 14px; border:1px solid #ddd; font-weight:600;">Manager</td>'
            . '<td colspan="3" style="padding:10px 14px; border:1px solid #ddd; font-style:italic;">Not yet signed</td>'
            . '</tr>';
    }

    return '<div class="tt-signature-block" style="margin-top:28px;">'
        . '<h4 style="margin:0 0 8px; font-size:14px; font-weight:700; border-bottom:2px solid #ddd; padding-bottom:6px;">Signatures</h4>'
        . '<table style="width:100%; border-collapse:collapse; font-size:13px;">'
        . '<thead><tr style="background:#f5f5f5;">'
        . '<th style="padding:8px 14px; border:1px solid #ddd; text-align:left; width:110px;">Role</th>'
        . '<th style="padding:8px 14px; border:1px solid #ddd; text-align:left;">Signed By</th>'
        . '<th style="padding:8px 14px; border:1px solid #ddd; text-align:left; width:200px;">Date &amp; Time</th>'
        . '<th style="padding:8px 14px; border:1px solid #ddd; text-align:left;">Certification</th>'
        . '</tr></thead>'
        . '<tbody>' . $emp_row . $mgr_row . '</tbody>'
        . '</table>'
        . '</div>';
}


/**
 * Build the canonical HTML table used for the single timesheet view + PDF generation.
 * This keeps older behavior (post_content holds the rendered table) while allowing
 * admins to edit tt_data in the metabox and have the output update immediately.
 */
function tt_build_timesheet_html($clean, $totals) {
    if (!is_array($clean) || empty($clean['days']) || !is_array($clean['days'])) return '';

    $html = '<h3>Time Sheet</h3><table class="widefat" id="ts_format_table"><thead><tr>'
          .'<th>Date</th><th>Regular Hours</th><th>Vacation</th><th>Sick</th>'
          .'<th>Personal</th><th>Holiday</th><th>Unpaid</th><th>Comp Time</th><th>Total</th>'
          .'</tr></thead><tbody>';

    // Per-day rows
    $by_day = isset($totals['by_day']) && is_array($totals['by_day']) ? $totals['by_day'] : [];
    for ($i=0; $i<14; $i++) {
        $d = $clean['days'][$i] ?? [];
        $iso = $d['date'] ?? '';
        $date_disp = $iso;
        if ($iso) {
            $dt = DateTime::createFromFormat('Y-m-d', $iso);
            if ($dt) $date_disp = $dt->format('n/j/Y');
        }

        $row = $by_day[$i] ?? [];
        $reg   = floatval($row['reg']   ?? 0);
        $vac   = floatval($row['vac']   ?? ($d['vac']  ?? 0));
        $sick  = floatval($row['sick']  ?? ($d['sick'] ?? 0));
        $pers  = floatval($row['pers']  ?? ($d['pers'] ?? 0));
        $hol   = floatval($row['hol']   ?? ($d['hol']  ?? 0));
        $unp   = floatval($row['unp']   ?? ($d['unp']  ?? 0));
        $ot    = floatval($row['ot']    ?? ($d['ot']   ?? 0));
        $total = floatval($row['total'] ?? 0);

        $html .= '<tr><td>'.esc_html($date_disp).'</td>'
               . '<td>'.number_format($reg,2).'</td>'
               . '<td>'.number_format($vac,2).'</td>'
               . '<td>'.number_format($sick,2).'</td>'
               . '<td>'.number_format($pers,2).'</td>'
               . '<td>'.number_format($hol,2).'</td>'
               . '<td>'.number_format($unp,2).'</td>'
               . '<td>'.number_format($ot,2).'</td>'
               . '<td>'.number_format($total,2).'</td></tr>';
    }

    // Footer totals
    $col = isset($totals['by_column']) && is_array($totals['by_column']) ? $totals['by_column'] : [];
    $html .= '</tbody><tfoot><tr><th>Totals</th>'
           . '<td>'.number_format(floatval($col['reg']  ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['vac']  ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['sick'] ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['pers'] ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['hol']  ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['unp']  ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($col['ot']   ?? 0),2).'</td>'
           . '<td>'.number_format(floatval($totals['grand_total'] ?? 0),2).'</td>'
           . '</tr>'
           . '<tr><th>Comp Time Earned</th><td colspan="8">'.esc_html(tt_comp_summary($totals)).'</td></tr>'
           . '</tfoot></table>';

    return $html;
}

/**
 * One line about comp time earned, e.g. "7.00 (Week 1: 5.00, Week 2: 2.00). Hours worked
 * 87.00; Regular counts up to 40 a week, paid leave included."
 */
function tt_comp_summary($totals) {
    $comp  = floatval($totals['comp'] ?? 0);
    $weeks = $totals['weeks'] ?? [];
    $f = function ($v) { return number_format(floatval($v), 2); };
    if ($comp <= 0) return $f(0) . ' (no week over ' . TT_WEEK_HOURS . ' hours)';
    return $f($comp) . ' (Week 1: ' . $f($weeks[0]['comp'] ?? 0) . ', Week 2: ' . $f($weeks[1]['comp'] ?? 0) . '). '
         . 'Hours worked ' . $f($totals['by_column']['reg_worked'] ?? 0) . '; Regular counts up to '
         . TT_WEEK_HOURS . ' a week, paid leave included.';
}

/**
 * Normalize a pay-period start to ISO Y-m-d on a Sunday (handles m/d/Y etc.; a Saturday
 * moves forward a day, any other weekday back to the previous Sunday). '' if unparseable.
 */
function tt_normalize_period_start($raw) {
    $ts = strtotime((string)$raw);
    if (!$ts) return '';
    $dt = new DateTime(date('Y-m-d', $ts));
    $dow = intval($dt->format('w')); // 0=Sun, 6=Sat
    if ($dow === 6) {
        $dt->modify('+1 day');
    } elseif ($dow !== 0) {
        $dt->modify('last sunday');
    }
    return $dt->format('Y-m-d');
}

// Time In/Out pairs per day. Each day stores them as tt_data['days'][$i]['shifts'], a list of
// TT_SHIFTS ['in' => 'HH:MM', 'out' => 'HH:MM'] entries (blank strings when unused).
// Employees see the first TT_SHIFTS_DEFAULT on the entry form and can add the rest;
// managers/admins always see all of them.
define('TT_SHIFTS', 4);
define('TT_SHIFTS_DEFAULT', 2);

/** A day's shifts, cleaned and padded/trimmed to exactly TT_SHIFTS entries. */
function tt_clean_shifts($shifts) {
    $shifts = is_array($shifts) ? array_values($shifts) : [];
    $out = [];
    for ($n = 0; $n < TT_SHIFTS; $n++) {
        $s = isset($shifts[$n]) ? (array)$shifts[$n] : [];
        $out[] = [
            'in'  => sanitize_text_field($s['in']  ?? ''),
            'out' => sanitize_text_field($s['out'] ?? ''),
        ];
    }
    return $out;
}

// Helpers: sanitize + time math + totals
function tt_sanitize_timesheet($data) {
    $out = [
        'period_start' => isset($data['period_start']) ? sanitize_text_field($data['period_start']) : '',
        'employee'     => isset($data['employee']) ? sanitize_text_field($data['employee']) : '',
        'supervisor'   => isset($data['supervisor']) ? sanitize_text_field($data['supervisor']) : '',
        'days'         => []
    ];
    for ($i=0; $i<14; $i++) {
        $row = isset($data['days'][$i]) ? (array)$data['days'][$i] : [];
        $one = [
            'date'   => sanitize_text_field($row['date'] ?? ''),
            'shifts' => tt_clean_shifts($row['shifts'] ?? []),
            'vac'  => tt_clean_leave($row['vac']  ?? 0),
            'sick' => tt_clean_leave($row['sick'] ?? 0),
            'pers' => tt_clean_leave($row['pers'] ?? 0),
            'hol'  => tt_clean_hours($row['hol']  ?? 0),
            'unp'  => tt_clean_hours($row['unp']  ?? 0),
            'ot'   => tt_clean_hours($row['ot']   ?? 0),
        ];
        $out['days'][$i] = $one;
    }
    return $out;
}

/** A holiday/unpaid/comp time hours value: 0–24, rounded to the nearest half hour (as the form offers). */
function tt_clean_hours($v) {
    $h = is_numeric($v) ? (float)$v : 0.0;
    $h = min(24.0, max(0.0, $h));
    return round($h * 2) / 2;
}

// Vacation, sick and personal leave are charged in tenths of an hour (contract Articles
// 27.03, 28.03, 29.04), up to one 8-hour day.
define('TT_LEAVE_MAX', 8);

/** A vacation/sick/personal hours value: 0–TT_LEAVE_MAX, rounded to the nearest 0.1 hour. */
function tt_clean_leave($v) {
    $h = is_numeric($v) ? (float)$v : 0.0;
    $h = min((float) TT_LEAVE_MAX, max(0.0, $h));
    return round($h * 10) / 10;
}

function tt_time_to_hours($t) {
    if (!$t || !preg_match('/^\d{1,2}:\d{2}$/', $t)) return null;
    list($h,$m) = array_map('intval', explode(':', $t));
    if ($h > 47 || $m > 59) return null;
    return $h + ($m/60.0);
}

/**
 * Check each day's In/Out pairs. There are no overnight shifts, so Out must be after In.
 * With $require_complete, a pair with only one of In/Out filled is also an error.
 * A day's shifts may touch (Out 1 = In 2) but not overlap.
 * Returns human-readable error strings (empty if all good).
 */
function tt_validate_time_pairs($days, $require_complete = false) {
    $errors = [];
    foreach ((array)$days as $i => $d) {
        $label = !empty($d['date']) ? date('D n/j', strtotime($d['date'])) : 'Day '.($i + 1);
        $spans = []; // shift number => [start, end] for the valid pairs
        foreach (tt_clean_shifts($d['shifts'] ?? []) as $k => $s) {
            $n = $k + 1;
            if ($s['in'] === '' && $s['out'] === '') continue;
            if ($s['in'] === '' || $s['out'] === '') {
                if ($require_complete) $errors[] = "$label, shift $n: enter both a Time In and a Time Out.";
                continue;
            }
            $a = tt_time_to_hours($s['in']);
            $b = tt_time_to_hours($s['out']);
            if ($a === null || $b === null) {
                $errors[] = "$label, shift $n: invalid time.";
            } elseif ($b <= $a) {
                $errors[] = "$label, shift $n: Time Out ({$s['out']}) must be later than Time In ({$s['in']}).";
            } else {
                $spans[$n] = [$a, $b];
            }
        }
        foreach ($spans as $n => $x) {
            foreach ($spans as $m => $y) {
                if ($m > $n && $x[0] < $y[1] && $y[0] < $x[1]) {
                    $errors[] = "$label: shift $n and shift $m overlap.";
                }
            }
        }
    }
    return $errors;
}

/** Worked hours for one day: the sum of its In/Out pairs. */
function tt_day_shift_hours($day) {
    $h = 0.0;
    foreach (tt_clean_shifts($day['shifts'] ?? []) as $s) {
        $h += tt_span_hours($s['in'], $s['out']);
    }
    return $h;
}

function tt_span_hours($in, $out) {
    $a = tt_time_to_hours($in);
    $b = tt_time_to_hours($out);
    if ($a===null || $b===null) return 0.0;
    $d = $b - $a;
    return $d > 0 ? round($d, 2) : 0.0;
}

function tt_calculate_totals($clean) {
    $col = ['reg'=>0,'vac'=>0,'sick'=>0,'pers'=>0,'hol'=>0,'unp'=>0,'ot'=>0,'daily_total'=>0];
    $by_day = [];

    $days = isset($clean['days']) && is_array($clean['days']) ? $clean['days'] : [];
    foreach ($days as $i => $d) {
        $reg = tt_day_shift_hours($d);
        $vac = (float)($d['vac'] ?? 0);
        $sick= (float)($d['sick']?? 0);
        $pers= (float)($d['pers']?? 0);
        $hol = (float)($d['hol'] ?? 0);
        $unp = (float)($d['unp'] ?? 0);
        $ot  = (float)($d['ot']  ?? 0);

        $day_total = round($reg + $vac + $sick + $pers + $hol + $unp + $ot, 2);

        $by_day[$i] = [
            'date' => $d['date'] ?? '',
            'reg'  => round($reg,2),
            'vac'  => $vac, 'sick'=>$sick, 'pers'=>$pers, 'hol'=>$hol, 'unp'=>$unp, 'ot'=>$ot,
            'total'=> $day_total,
        ];

        $col['reg']  += $reg;
        $col['vac']  += $vac;
        $col['sick'] += $sick;
        $col['pers'] += $pers;
        $col['hol']  += $hol;
        $col['unp']  += $unp;
        $col['ot']   += $ot;
        $col['daily_total'] += $day_total;
    }

    foreach ($col as $k=>$v) $col[$k] = round($v,2);

    // Comp time earned: hours over 40 in a week (days 1–7, days 8–14), with paid leave
    // (vacation, sick, personal, holiday, comp time used) counting toward the 40. Unpaid
    // leave doesn't count. The excess comes out of worked hours, so Regular stops at 40 a
    // week less paid leave, and the grand total at 80 plus any unpaid leave. Per-day rows
    // keep the actual hours worked. Mirrored in tt-time-tracker.js and admin-timesheet.js.
    $weeks = [];
    $comp = 0.0;
    for ($w = 0; $w < 2; $w++) {
        $worked = 0.0; $paid = 0.0;
        foreach (array_slice($by_day, $w * 7, 7) as $r) {
            $worked += $r['reg'];
            $paid   += $r['vac'] + $r['sick'] + $r['pers'] + $r['hol'] + $r['ot'];
        }
        $worked = round($worked, 2); $paid = round($paid, 2);
        $earned = round(min($worked, max(0.0, $worked + $paid - TT_WEEK_HOURS)), 2);
        $weeks[$w] = ['worked' => $worked, 'paid' => $paid, 'total' => round($worked + $paid, 2), 'comp' => $earned];
        $comp += $earned;
    }
    $comp = round($comp, 2);
    $col['reg_worked'] = $col['reg'];               // actual hours worked
    $col['reg']        = round($col['reg'] - $comp, 2); // what's paid as regular
    $grand = round($col['daily_total'] - $comp, 2);

    return [
        'by_day'      => $by_day,
        'by_column'   => $col,
        'weeks'       => $weeks,
        'comp'        => $comp,
        'grand_total' => $grand,
    ];
}

/** Hours in a week before the excess is banked as comp time (see tt_calculate_totals). */
define('TT_WEEK_HOURS', 40);

/** True if a stored tt_totals predates the comp-time fields and should be recalculated. */
function tt_totals_stale($totals) {
    return !is_array($totals) || empty($totals['by_day']) || !isset($totals['comp']);
}


// Attempt to seed tt_data from existing post_content table when missing (legacy posts).
function tt_seed_data_if_missing($post_id){
    $data = get_post_meta($post_id, 'tt_data', true);
    if (is_array($data) && !empty($data['days'])) return $data;

    $html = get_post_field('post_content', $post_id);
    if (empty($html)) return $data;

    // Very simple parser: pull tbody rows and extract 9 <td> values per row in expected order.
    $days = [];
    if (preg_match('/<tbody>(.*?)<\/tbody>/is', $html, $m)){
        $tbody = $m[1];
        if (preg_match_all('/<tr>(.*?)<\/tr>/is', $tbody, $rows)){
            $i = 0;
            foreach ($rows[1] as $tr){
                if ($i>=14) break;
                if (preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $tr, $cells)){
                    $cells = array_map(function($c){
                        $c = wp_strip_all_tags($c);
                        $c = html_entity_decode($c, ENT_QUOTES | ENT_HTML5, get_bloginfo('charset'));
                        return trim($c);
                    }, $cells[1]);
                    // Expect: [date, reg, vac, sick, pers, hol, unp, ot, total]
                    $date = $cells[0] ?? '';
                    // Normalize date to Y-m-d if possible
                    $date_iso = '';
                    if ($date){
                        // Accept formats like n/j/Y
                        $dt = DateTime::createFromFormat('n/j/Y', $date);
                        if (!$dt) $dt = DateTime::createFromFormat('Y-m-d', $date);
                        if ($dt) $date_iso = $dt->format('Y-m-d');
                    }
                    $days[$i] = [
                        'date' => $date_iso,
                        'shifts' => tt_clean_shifts([]),
                        'vac'  => floatval($cells[2] ?? 0),
                        'sick' => floatval($cells[3] ?? 0),
                        'pers' => floatval($cells[4] ?? 0),
                        'hol'  => floatval($cells[5] ?? 0),
                        'unp'  => floatval($cells[6] ?? 0),
                        'ot'   => floatval($cells[7] ?? 0),
                    ];
                    $i++;
                }
            }
        }
    }

    if (!empty($days)){
        // Try to infer a period_start as the first date
        $period_start = $days[0]['date'] ?? '';
        $data = [
            'period_start' => $period_start,
            'employee'     => get_post_meta($post_id, 'employee', true), // may not exist
            'supervisor'   => get_post_meta($post_id, 'supervisor', true), // may not exist
            'days'         => $days
        ];
        update_post_meta($post_id, 'tt_data', $data);
        if (function_exists('tt_calculate_totals')){
            $totals = tt_calculate_totals($data);
            update_post_meta($post_id, 'tt_totals', $totals);
        }
        return $data;
    }
    return $data;
}

// 4) Admin JS + styles for live preview
add_action('admin_enqueue_scripts', function ($hook) {
    global $post_type;
    if ($post_type !== 'timesheet') return;
    wp_enqueue_script('tt-admin-editor', plugins_url('assets/admin-timesheet.js', __FILE__), ['jquery'], filemtime(plugin_dir_path(__FILE__) . 'assets/admin-timesheet.js'), true);
    wp_enqueue_style('tt-admin-editor-css', plugins_url('assets/admin-timesheet.css', __FILE__), [], '1.0');
});



// ==== Admin: View & Print (preview + server-side PDF) ====

// 5) Metabox with View/Print buttons
add_action('add_meta_boxes', function () {
    add_meta_box(
        'tt_view_print',
        __('View & Print','oac'),
        function(\WP_Post $post){
            $permalink = get_permalink($post);
            echo '<p><a class="button button-primary" target="_blank" href="'.esc_url($permalink).'">'.esc_html__('Open Printable View','oac').'</a> ';
            echo '<a class="button" target="_blank" href="'.esc_url(tt_pdf_url($post->ID)).'">'.esc_html__('Download PDF','oac').'</a></p>';
            echo '<p class="description">'.esc_html__('The PDF has two pages: the summary with signatures, then the time worksheet with every Time In/Out.', 'oac').'</p>';
        },
        'timesheet',
        'side',
        'high'
    );
});

// 6) After update, show admin notice with quick links
add_filter('redirect_post_location', function($location){
    if (isset($_POST['post_type']) && $_POST['post_type']==='timesheet') {
        $location = add_query_arg('tt_updated', 1, $location);
    }
    return $location;
});
add_action('admin_notices', function(){
    if (!isset($_GET['tt_updated']) || get_current_screen()->post_type!=='timesheet') return;
    $post_id = isset($_GET['post']) ? intval($_GET['post']) : 0;
    if (!$post_id) return;
    $permalink = get_permalink($post_id);
    $pdf_url = tt_pdf_url($post_id);
    echo '<div class="notice notice-success is-dismissible"><p><strong>'.esc_html__('Timesheet updated.', 'oac').'</strong> ';
    echo '<a target="_blank" href="'.esc_url($permalink).'">'.esc_html__('Open Printable View','oac').'</a> | ';
    echo '<a target="_blank" href="'.esc_url($pdf_url).'">'.esc_html__('Download PDF','oac').'</a>';
    echo '</p></div>';
});

// 7) Public handler to stream a PDF with Dompdf
add_action('template_redirect', function(){
    if ( !isset($_GET['tt_pdf'], $_GET['post_id']) ) return;
    $post_id = intval($_GET['post_id']);
    if (!$post_id) return;

    // Security: timesheets contain employee PII, so always require login + nonce,
    // and only let the employee, their assigned manager, or editors/admins download.
    if ( !is_user_logged_in() ) {
        auth_redirect(); // redirects to login and exits
    }
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tt_pdf_'.$post_id)) {
        wp_die(__('Invalid PDF request.', 'oac'), '', ['response' => 403]);
    }

    $post = get_post($post_id);
    if (!$post || $post->post_type !== 'timesheet') return;

    if (!tt_user_can_view_timesheet($post_id)) {
        wp_die(__('You are not allowed to download this timesheet.', 'oac'), '', ['response' => 403]);
    }

    // Stream with Dompdf: page 1 summary, page 2 time worksheet (US Letter, portrait).
    $dompdf = tt_render_pdf(tt_build_pdf_html($post_id));
    $slug = sanitize_title(get_the_title($post_id));
    $dompdf->stream($slug.'.pdf', ['Attachment' => true]);
    exit;
});

/**
 * Render PDF HTML on US Letter, portrait. A "{{PAGES}}" placeholder becomes the page count:
 * Dompdf has no counter(pages), so it renders once to count, then again with the number.
 */
function tt_render_pdf($html) {
    $render = function ($h) {
        $d = new Dompdf();
        $d->loadHtml($h);
        $d->setPaper('letter', 'portrait');
        $d->render();
        return $d;
    };
    $dompdf = $render(str_replace('{{PAGES}}', '0', $html));
    if (strpos($html, '{{PAGES}}') !== false) {
        $dompdf = $render(str_replace('{{PAGES}}', (string)$dompdf->getCanvas()->get_page_count(), $html));
    }
    return $dompdf;
}

/** Link that downloads a timesheet's PDF (checked by the template_redirect handler above). */
function tt_pdf_url($post_id) {
    return add_query_arg([ 'tt_pdf' => 1, 'post_id' => $post_id, '_wpnonce' => wp_create_nonce('tt_pdf_'.$post_id) ], home_url('/'));
}

/** "8:30 AM" from a stored "08:30"; '' when blank. */
function tt_pdf_time($t) {
    if ($t === '' || $t === null) return '';
    $ts = strtotime('2000-01-01 ' . $t);
    return $ts ? date('g:i A', $ts) : (string)$t;
}

/**
 * The PDF's HTML (rendered by Dompdf, so CSS 2.1 tables only — no flex/grid).
 * Page 1: header, status, daily hours by category with totals, and signatures.
 * Page 2: the time worksheet — every Time In/Out pair (always all TT_SHIFTS) and the
 * day's worked hours, with a totals row. Both pages are sized to fit one Letter page each.
 */
function tt_build_pdf_html($post_id) {
    $tt_data = get_post_meta($post_id, 'tt_data', true);
    $tt_data = tt_sanitize_timesheet(is_array($tt_data) ? $tt_data : []);
    $tt_totals = get_post_meta($post_id, 'tt_totals', true);
    if (tt_totals_stale($tt_totals)) {
        $tt_totals = tt_calculate_totals($tt_data);
    }
    $by_day = $tt_totals['by_day'] ?? [];
    $col    = $tt_totals['by_column'] ?? [];
    $hrs    = function ($v) { return esc_html(number_format_i18n(floatval($v), 2)); };
    $day_label = function ($iso, $i) {
        $dt = $iso ? DateTime::createFromFormat('Y-m-d', $iso) : false;
        return $dt ? $dt->format('D n/j/Y') : 'Day ' . ($i + 1);
    };

    $period = '';
    if ($tt_data['period_start'] && ($ps = DateTime::createFromFormat('Y-m-d', $tt_data['period_start']))) {
        $pe = (clone $ps)->modify('+13 days');
        $period = $ps->format('n/j/Y') . ' – ' . $pe->format('n/j/Y');
    }
    $state = get_post_meta($post_id, 'tt_state', true);
    if (!$state) $state = (get_post_status($post_id) === 'draft') ? 'draft' : 'submitted';
    $title = get_the_title($post_id);

    $meta_line = '<table class="meta"><tr>'
        . '<td><strong>Employee:</strong> ' . esc_html($tt_data['employee']) . '</td>'
        . '<td><strong>Supervisor:</strong> ' . esc_html($tt_data['supervisor'] ?: '—') . '</td>'
        . '<td><strong>Pay period:</strong> ' . esc_html($period) . '</td>'
        . '<td><strong>Status:</strong> ' . esc_html(ucwords(str_replace('_', ' ', $state))) . '</td>'
        . '</tr></table>';

    ob_start();
    ?>
    <html>
    <head>
        <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
        <style>
            @page { margin: 0.5in 0.5in 0.6in; }
            /* Helvetica is a PDF core font: every viewer has it, so nothing is embedded. (The
               vendored Dompdf ships DejaVu metrics but not the .ttf files, which garbles text.) */
            body { font-family: Helvetica, sans-serif; font-size: 10px; color: #222; }
            .org { font-size: 9px; color: #555; margin: 0 0 2px; }
            h1 { font-size: 16px; margin: 0 0 6px; }
            h2 { font-size: 13px; margin: 14px 0 6px; }
            table { width: 100%; border-collapse: collapse; }
            .grid th, .grid td { border: 1px solid #bbb; padding: 4px 5px; }
            .grid thead th, .grid tfoot th, .grid tfoot td { background: #f0f0f0; font-weight: bold; }
            .grid th { text-align: left; }
            .grid td.num, .grid th.num { text-align: right; }
            .grid td.time, .grid th.time { text-align: center; }
            .grid td.time { white-space: nowrap; }
            .grid .pair-start { border-left: 2px solid #888; }
            .meta td { padding: 2px 8px 2px 0; border: 0; }
            .page-break { page-break-before: always; }
            .tt-signature-block { page-break-inside: avoid; }
            /* The block's inline font-weight:600 has no Helvetica face, so Dompdf would fall back to Times. */
            .tt-signature-block td:first-child { font-weight: bold !important; }
            .note { font-size: 9px; color: #555; margin-top: 6px; }
            /* "Page 1 of 2" on every page. (Canvas page_text falls back to DejaVu, which isn't shipped.)
               Dompdf has no counter(pages), so the total is filled in by tt_render_pdf(). */
            .pdf-footer { position: fixed; bottom: -0.35in; right: 0; font-size: 8px; color: #666; }
            .pdf-footer .pagenum:before { content: counter(page); }
            /* Match the signature block (inline-styled for the web page) to the rest of the PDF. */
            .tt-signature-block h4 { font-size: 13px !important; }
            .tt-signature-block table { font-size: 10px !important; }
            .tt-signature-block th, .tt-signature-block td { padding: 5px 6px !important; }
        </style>
    </head>
    <body>
        <?php /* Dompdf has no counter(pages); the PDF handler renders twice and fills in {{PAGES}}. */ ?>
        <div class="pdf-footer">Page <span class="pagenum"></span> of {{PAGES}}</div>
        <?php /* ---------- Page 1: summary ---------- */ ?>
        <p class="org">Ohio Arts Council &middot; Biweekly Employee Timesheet</p>
        <h1><?php echo esc_html($title); ?></h1>
        <?php echo $meta_line; ?>

        <h2>Daily Hours</h2>
        <table class="grid">
            <thead><tr>
                <th>Date</th><th class="num">Regular</th><th class="num">Vacation</th><th class="num">Sick</th>
                <th class="num">Personal</th><th class="num">Holiday</th><th class="num">Unpaid</th>
                <th class="num">Comp Time</th><th class="num">Daily Total</th>
            </tr></thead>
            <tbody>
            <?php for ($i = 0; $i < 14; $i++):
                $r = $by_day[$i] ?? []; ?>
                <tr>
                    <td><?php echo esc_html($day_label($tt_data['days'][$i]['date'], $i)); ?></td>
                    <?php foreach (['reg', 'vac', 'sick', 'pers', 'hol', 'unp', 'ot', 'total'] as $k): ?>
                        <td class="num"><?php echo $hrs($r[$k] ?? 0); ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
            <tfoot><tr>
                <th>Totals</th>
                <?php foreach (['reg', 'vac', 'sick', 'pers', 'hol', 'unp', 'ot'] as $k): ?>
                    <td class="num"><?php echo $hrs($col[$k] ?? 0); ?></td>
                <?php endforeach; ?>
                <td class="num"><?php echo $hrs($tt_totals['grand_total'] ?? 0); ?></td>
            </tr><tr>
                <th>Comp Time Earned</th>
                <td colspan="8"><?php echo esc_html(tt_comp_summary($tt_totals)); ?></td>
            </tr></tfoot>
        </table>

        <?php echo tt_build_signature_block($post_id, true); ?>

        <?php /* ---------- Page 2: time worksheet ---------- */ ?>
        <div class="page-break"></div>
        <p class="org">Ohio Arts Council &middot; Biweekly Employee Timesheet</p>
        <h1>Time Worksheet</h1>
        <?php echo $meta_line; ?>

        <h2>Hours Worked</h2>
        <table class="grid">
            <thead><tr>
                <th>Date</th>
                <?php for ($n = 1; $n <= TT_SHIFTS; $n++): ?>
                    <th class="time pair-start">In <?php echo $n; ?></th><th class="time">Out <?php echo $n; ?></th>
                <?php endfor; ?>
                <th class="num pair-start">Total Hours</th>
            </tr></thead>
            <tbody>
            <?php for ($i = 0; $i < 14; $i++):
                $d = $tt_data['days'][$i]; ?>
                <tr>
                    <td><?php echo esc_html($day_label($d['date'], $i)); ?></td>
                    <?php foreach ($d['shifts'] as $s): ?>
                        <td class="time pair-start"><?php echo esc_html(tt_pdf_time($s['in'])); ?></td>
                        <td class="time"><?php echo esc_html(tt_pdf_time($s['out'])); ?></td>
                    <?php endforeach; ?>
                    <td class="num pair-start"><?php echo $hrs($by_day[$i]['reg'] ?? 0); ?></td>
                </tr>
            <?php endfor; ?>
            </tbody>
            <tfoot><tr>
                <th colspan="<?php echo 1 + 2 * TT_SHIFTS; ?>" style="text-align:right;">Total hours (Regular)</th>
                <td class="num pair-start"><?php echo $hrs($col['reg'] ?? 0); ?></td>
            </tr><tr>
                <th colspan="<?php echo 1 + 2 * TT_SHIFTS; ?>" style="text-align:right;">Comp Time earned</th>
                <td class="num pair-start"><?php echo $hrs($tt_totals['comp'] ?? 0); ?></td>
            </tr></tfoot>
        </table>
        <p class="note">Each day's Total Hours is time worked from the In/Out pairs. Hours over <?php echo TT_WEEK_HOURS; ?> in a week (days 1–7, days 8–14), paid leave included, are Comp Time earned, so Regular plus paid leave stops at <?php echo TT_WEEK_HOURS; ?> a week. Leave and comp time used are on page 1.</p>
    </body>
    </html>
    <?php
    return ob_get_clean();
}



// NOTE: A duplicate tt_build_timesheet_html($post_id, $include_heading) function and an
// old the_content filter that called it used to live here. Both were dead code — the
// filter passed a post ID into the real tt_build_timesheet_html($clean, $totals) defined
// above (line ~737), which always returned '' for a non-array $clean, and that empty
// result was silently overwritten by tt_render_timesheet_content_from_meta() further
// down anyway. Removed for clarity; see tt_render_timesheet_content_from_meta() for the
// actual single-timesheet-view renderer.



/**
 * Can this user view a timesheet? True for the employee it belongs to, the employee's
 * assigned manager (and admins), and anyone who can edit it (admins/editors).
 */
function tt_user_can_view_timesheet($timesheet_id, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    $post = get_post($timesheet_id);
    if (!$post || $post->post_type !== 'timesheet') return false;
    $emp_uid = intval(get_post_meta($post->ID, 'employee_user_id', true));
    if ($user_id === intval($post->post_author) || ($emp_uid && $user_id === $emp_uid)) return true;
    if (tt_user_can_manage_timesheet($post->ID, $user_id)) return true;
    return user_can($user_id, 'edit_post', $post->ID);
}

// Require login for pages that render the time tracker form (shortcode) and for Timesheet views.
add_action('template_redirect', 'tt_require_login_for_timesheet_pages');
function tt_require_login_for_timesheet_pages(){
    if (is_admin()) return;

    // Always require login for Timesheet post type on the front-end
    if (is_singular('timesheet') || is_post_type_archive('timesheet')) {
        if (!is_user_logged_in()) {
            wp_redirect(wp_login_url(home_url(add_query_arg([], $GLOBALS['wp']->request))));
            exit;
        }
        // Logged in isn't enough: only the employee, their manager, or editors/admins may view.
        if (is_singular('timesheet') && !tt_user_can_view_timesheet(get_queried_object_id())) {
            wp_die('You do not have permission to view this timesheet.', 'Not allowed', ['response' => 403]);
        }
        return;
    }

    // Require login for any page/post containing our shortcode
    if (is_singular()) {
        global $post;
        if ($post && isset($post->post_content) && has_shortcode($post->post_content, 'time_tracker_form')) {
            if (!is_user_logged_in()) {
                // Reduce caching issues for this page
                if(!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
                if(!defined('DONOTCACHEDB')) define('DONOTCACHEDB', true);
                nocache_headers();
                wp_redirect(wp_login_url(tt_form_return_url(get_permalink($post))));
                exit;
            }
        }
    }

    // If the front page is the timesheet page (common setup), require login there too.
    if (is_front_page() && !is_user_logged_in()) {
        if(!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        if(!defined('DONOTCACHEDB')) define('DONOTCACHEDB', true);
        nocache_headers();
        wp_redirect(wp_login_url(tt_form_return_url(home_url('/'))));
        exit;
    }
}

/** $url plus the form's deep-link args (pay_period, timesheet_id) from this request, so they survive login. */
function tt_form_return_url($url) {
    $args = array_filter([
        'pay_period'   => tt_normalize_period_start(sanitize_text_field(wp_unslash($_GET['pay_period'] ?? ''))),
        'timesheet_id' => intval($_GET['timesheet_id'] ?? 0),
    ]);
    return $args ? add_query_arg($args, $url) : $url;
}

// The /timesheets/ archive (and its feed) would otherwise list every employee's sheets
// to any logged-in user. Limit non-editors to their own; managers use the Manager Dashboard.
add_action('pre_get_posts', 'tt_limit_timesheet_archive');
function tt_limit_timesheet_archive($query){
    if (is_admin() || !$query->is_main_query() || !$query->is_post_type_archive('timesheet')) return;
    if (current_user_can('edit_others_posts')) return;
    // Logged-out users are redirected by tt_require_login_for_timesheet_pages; author__in [0] matches nothing meanwhile.
    $query->set('author__in', [get_current_user_id()]);
}

// Keep timesheet URLs/titles (which contain employee names) out of public discovery endpoints.
add_filter('wp_sitemaps_post_types', function($post_types){
    unset($post_types['timesheet']);
    return $post_types;
});
add_filter('oembed_response_data', function($data, $post){
    return ($post && $post->post_type === 'timesheet') ? false : $data;
}, 10, 2);



// =============================================================================
// === Top-of-page nav bar (My Timesheets | Biweekly Entry | Manager Dashboard)
// =============================================================================

/**
 * Render the three-link nav bar shown at the top of the Biweekly Entry page.
 *
 * @param string $active Which link is the current page: 'entry' | 'mine' | 'manager'.
 * @return string HTML for the nav bar.
 */
function tt_render_nav_bar($active = 'entry'){
    if(!is_user_logged_in()) return '';

    // Resolve link targets.
    // - My Timesheets page URL is configured in Settings → Timesheets (the admin
    //   creates the page manually and pastes its URL there). If unset, we fall
    //   back to a sensible /my-timesheets/ guess so the link still works once
    //   that page exists.
    $mine_url = get_option('tt_my_timesheets_url', '');
    if(!$mine_url){
        $mine_url = home_url('/my-timesheets/');
    }
    // The entry form is usually the front page; only trust get_permalink() when we're on it.
    $entry_url   = ($active === 'entry' && get_permalink()) ? get_permalink() : home_url('/');
    $manager_url = tt_manager_dashboard_url();

    $is_manager = function_exists('tt_user_is_manager') ? tt_user_is_manager() : false;

    $links = [
        'mine'    => ['url' => $mine_url,    'label' => 'My Timesheets',           'show' => true],
        'entry'   => ['url' => $entry_url,   'label' => 'Biweekly Employee Entry', 'show' => true],
        'manager' => ['url' => $manager_url, 'label' => 'Manager Dashboard',       'show' => $is_manager],
    ];

    ob_start();
    echo '<nav class="tt-nav" aria-label="Time Tracker navigation">';
    $first = true;
    foreach($links as $key => $link){
        if(!$link['show']) continue;
        if(!$first) echo '<span class="tt-nav-sep" aria-hidden="true">|</span>';
        $first = false;
        $is_active = ($key === $active);
        $class = 'tt-nav-link' . ($is_active ? ' tt-nav-link--active' : '');
        if($is_active){
            echo '<span class="'.esc_attr($class).'" aria-current="page">'.esc_html($link['label']).'</span>';
        } else {
            echo '<a class="'.esc_attr($class).'" href="'.esc_url($link['url']).'">'.esc_html($link['label']).'</a>';
        }
    }
    // Log out lives here so it's on every plugin page (managers have no WP toolbar).
    $me = wp_get_current_user();
    echo '<span class="tt-nav-user">'.esc_html($me->display_name)
        .' <a class="tt-nav-logout" href="'.esc_url(wp_logout_url(home_url('/'))).'">Log out</a></span>';
    echo '</nav>';
    return ob_get_clean();
}

/**
 * Settings page: Timesheets → Settings.
 * Lets the admin set the URL of the front-end "My Timesheets" page they create manually.
 */
add_action('admin_menu', 'tt_add_settings_submenu');
function tt_add_settings_submenu(){
    add_submenu_page(
        'edit.php?post_type=timesheet',
        'Time Tracker Settings',
        'Settings',
        'manage_options',
        'tt-settings',
        'tt_render_settings_page'
    );
}

add_action('admin_init', 'tt_register_settings');
function tt_register_settings(){
    register_setting('tt_settings_group', 'tt_my_timesheets_url', [
        'type'              => 'string',
        'sanitize_callback' => 'esc_url_raw',
        'default'           => '',
    ]);
    register_setting('tt_settings_group', 'tt_manager_dashboard_url', [
        'type'              => 'string',
        'sanitize_callback' => 'esc_url_raw',
        'default'           => '',
    ]);
    register_setting('tt_settings_group', 'tt_approval_notify_users', [
        'type'              => 'array',
        'sanitize_callback' => 'tt_sanitize_user_ids',
        'default'           => [],
    ]);
}

/** A list of existing user IDs (unchecked boxes post nothing, so a missing value means none). */
function tt_sanitize_user_ids($ids){
    $ids = array_unique(array_filter(array_map('intval', (array) $ids)));
    return array_values(array_filter($ids, 'get_userdata'));
}

/** Users emailed whenever a timesheet is approved (e.g. Human Resources). */
function tt_approval_notify_user_ids(){
    return tt_sanitize_user_ids(get_option('tt_approval_notify_users', []));
}

function tt_render_settings_page(){
    if(!current_user_can('manage_options')) return;
    ?>
    <div class="wrap">
        <h1>Time Tracker Settings</h1>
        <form method="post" action="options.php">
            <?php settings_fields('tt_settings_group'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="tt_my_timesheets_url">My Timesheets page URL</label></th>
                    <td>
                        <input type="url"
                               id="tt_my_timesheets_url"
                               name="tt_my_timesheets_url"
                               class="regular-text"
                               value="<?php echo esc_attr(get_option('tt_my_timesheets_url', '')); ?>"
                               placeholder="<?php echo esc_attr(home_url('/my-timesheets/')); ?>">
                        <p class="description">
                            Full URL of the page where you placed the <code>[my_timesheets]</code> shortcode.
                            Used by the nav bar at the top of the Biweekly Entry page.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="tt_manager_dashboard_url">Manager Dashboard page URL</label></th>
                    <td>
                        <input type="url"
                               id="tt_manager_dashboard_url"
                               name="tt_manager_dashboard_url"
                               class="regular-text"
                               value="<?php echo esc_attr(get_option('tt_manager_dashboard_url', '')); ?>"
                               placeholder="<?php echo esc_attr(home_url('/manager-dashboard/')); ?>">
                        <p class="description">
                            Full URL of the page where you placed the <code>[tt_manager_dashboard]</code> shortcode.
                            Timesheet Managers are sent here after login and whenever they try to open wp-admin.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Notify on approval</th>
                    <td>
                        <fieldset>
                            <legend class="screen-reader-text">Notify on approval</legend>
                            <!-- Posts something even with every box unchecked, so unchecking all saves "none". -->
                            <input type="hidden" name="tt_approval_notify_users[]" value="0">
                            <?php
                            $notify = tt_approval_notify_user_ids();
                            $admins = get_users(['role' => 'administrator', 'orderby' => 'display_name']);
                            foreach ($admins as $a): ?>
                                <label style="display:block;margin-bottom:4px;">
                                    <input type="checkbox" name="tt_approval_notify_users[]"
                                           value="<?php echo intval($a->ID); ?>" <?php checked(in_array($a->ID, $notify, true)); ?>>
                                    <?php echo esc_html($a->display_name); ?>
                                    <span class="description">(<?php echo esc_html($a->user_login); ?>, <?php echo esc_html($a->user_email); ?>)</span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (!$admins): ?><p>No administrators found.</p><?php endif; ?>
                        </fieldset>
                        <p class="description">
                            Each checked administrator (for example Human Resources) is emailed whenever a manager approves a timesheet,
                            and again if that approval is later withdrawn.
                            No one is emailed about an approval they made themselves.
                        </p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}


// Employee dashboard: list current user's timesheets
add_shortcode('my_timesheets', 'tt_my_timesheets_shortcode');
function tt_my_timesheets_shortcode($atts = []){
    if(!is_user_logged_in()){
        $login_url = wp_login_url(get_permalink());
        return '<p><strong>Please log in.</strong> <a href="'.esc_url($login_url).'">Log in</a></p>';
    }
    $atts = shortcode_atts([
        'form_url' => home_url('/'),
        'per_page' => 10,
    ], $atts);

    $per_page   = max(1, intval($atts['per_page']));
    $paged      = max(1, intval($_GET['ts_page'] ?? 1));
    $form_url   = $atts['form_url'];
    $current_url = get_permalink() ?: home_url('/');

    $q = new WP_Query([
        'post_type'      => 'timesheet',
        'author'         => get_current_user_id(),
        'post_status'    => ['draft','publish'],
        'posts_per_page' => $per_page,
        'paged'          => $paged,
        'orderby'        => 'date',
        'order'          => 'DESC',
    ]);

    ob_start();
    echo tt_render_nav_bar('mine');
    echo '<h3>My Timesheets</h3>';
    if(!$q->have_posts()){
        echo '<p>No timesheets yet.</p>';
        return ob_get_clean();
    }

    $total_pages = intval($q->max_num_pages);

    echo '<table class="widefat striped tt-timesheets-table"><thead><tr><th>Pay Period</th><th>Status</th><th>Last Updated</th><th>Actions</th></tr></thead><tbody>';
    while($q->have_posts()){ $q->the_post();
        $id = get_the_ID();
        $data = get_post_meta($id, 'tt_data', true);
        $state = get_post_meta($id, 'tt_state', true);
        if(!$state){ $state = (get_post_status($id)==='draft') ? 'draft' : 'submitted'; }
        $start = '';
        if(is_array($data) && !empty($data['period_start'])) $start = $data['period_start'];
        $label = $start ? esc_html($start) : esc_html(get_the_date('Y-m-d'));
        $end_label = '';
        if($start){
            try{ $dt = DateTime::createFromFormat('Y-m-d', $start); if($dt){ $dt->modify('+13 days'); $end_label = $dt->format('Y-m-d'); } }catch(Exception $e){}
        }
        $period       = $start ? ($label.' – '.esc_html($end_label)) : esc_html(get_the_title());
        $continue_url = add_query_arg(['pay_period'=>$start, 'timesheet_id'=>$id], $form_url);
        $view_url     = get_permalink($id);

        // Status badge colour
        // Same colors as the status badge on the entry form (css .tt-state-badge--*).
        $badge_color = ['draft'=>'#d63638','submitted'=>'#2271b1','approved'=>'#008a20','needs_changes'=>'#b35900'];
        $color = $badge_color[$state] ?? '#888';

        echo '<tr>';
        echo '<td>'.$period.'</td>';
        echo '<td><span style="display:inline-block;padding:2px 8px;border-radius:999px;background:'.esc_attr($color).';color:#fff;font-size:0.85em;">'.esc_html(ucwords(str_replace('_',' ', $state))).'</span></td>';
        echo '<td>'.esc_html(get_the_modified_date('Y-m-d g:ia')).'</td>';
        echo '<td>';
        if($start){
            echo '<a class="button" href="'.esc_url($continue_url).'">Continue</a> ';
        }
        // WordPress only shows draft posts to users who can edit them, so for most employees
        // View would 404 on a draft; Continue opens it in the form instead.
        if(get_post_status($id) === 'publish' || current_user_can('edit_post', $id)){
            echo '<a class="button" href="'.esc_url($view_url).'">View</a>';
        }
        echo '</td>';
        echo '</tr>';
    }
    wp_reset_postdata();
    echo '</tbody></table>';

    // Pagination
    if($total_pages > 1){
        echo '<div class="tt-pagination" style="margin-top:10px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">';
        for($p = 1; $p <= $total_pages; $p++){
            $url    = add_query_arg('ts_page', $p, $current_url);
            $active = ($p === $paged);
            $style  = $active
                ? 'display:inline-block;padding:4px 10px;border-radius:4px;background:#0073aa;color:#fff;text-decoration:none;font-weight:bold;'
                : 'display:inline-block;padding:4px 10px;border-radius:4px;background:#f0f0f0;color:#333;text-decoration:none;border:1px solid #ccc;';
            echo '<a href="'.esc_url($url).'" style="'.esc_attr($style).'" aria-current="'.($active?'page':'false').'">'.esc_html($p).'</a>';
        }
        echo '<span style="color:#666;font-size:0.9em;">Page '.esc_html($paged).' of '.esc_html($total_pages).'</span>';
        echo '</div>';
    }

    return ob_get_clean();
}



add_action('wp_ajax_tt_get_my_timesheet', 'tt_ajax_get_my_timesheet');
function tt_ajax_get_my_timesheet(){
    check_ajax_referer('tt_ajax_nonce','nonce');
    if(!is_user_logged_in()){
        wp_send_json_error(['message'=>'not_logged_in'], 403);
    }

    $pay_period = sanitize_text_field($_POST['pay_period'] ?? '');
    if(!$pay_period){
        wp_send_json_error(['message'=>'missing_pay_period'], 400);
    }

    // Whose sheet to load: the employee picked in the dropdown (admins/managers), else self.
    $target_uid = intval($_POST['employee_uid'] ?? 0) ?: get_current_user_id();
    if(!tt_user_can_file_for($target_uid)){
        wp_send_json_error(['message'=>'not_allowed'], 403);
    }

    $id = tt_find_timesheet_for($target_uid, $pay_period, intval($_POST['timesheet_id'] ?? 0));
    if(!$id){
        wp_send_json_success(['found'=>false]);
    }

    $data = get_post_meta($id,'tt_data',true);
    $data = is_array($data) ? tt_sanitize_timesheet($data) : $data; // always TT_SHIFTS shifts per day
    $state = get_post_meta($id,'tt_state',true);
    if(!$state){ $state = (get_post_status($id)==='draft') ? 'draft' : 'submitted'; }

    wp_send_json_success([
        'found' => true,
        'timesheet_id' => $id,
        'state' => $state,
        'data' => $data,
        // Manager's note explaining what to fix, while the sheet is sent back.
        'changes_note' => ($state === 'needs_changes') ? (string)get_post_meta($id,'tt_changes_note',true) : '',
        // For the status line under the form.
        'view_url'     => (get_post_status($id) === 'publish') ? get_permalink($id) : '',
        'approved_by'  => ($state === 'approved')
            ? tt_user_display_name(get_post_meta($id,'tt_manager_signed_by',true), '') . (tt_signoff_flags($id)['self_approved'] ? ' (self-approved)' : '')
            : '',
    ]);
}






// Render Timesheet posts from saved meta (tt_data + tt_totals) so front-end/PDF never relies on post_content.
add_filter('the_content', 'tt_render_timesheet_content_from_meta', 20);
function tt_render_timesheet_content_from_meta($content){
    if(!is_singular('timesheet')) return $content;
    global $post;
    if(!$post || $post->post_type !== 'timesheet') return $content;

    $tt_data = get_post_meta($post->ID, 'tt_data', true);
    if(!is_array($tt_data) || empty($tt_data['days'])){
        return $content; // nothing to render
    }

    $state = get_post_meta($post->ID,'tt_state',true);
    if(!$state){ $state = (get_post_status($post->ID)==='draft') ? 'draft' : 'submitted'; }

    $tt_totals = get_post_meta($post->ID, 'tt_totals', true);
    if(tt_totals_stale($tt_totals)){
        if(function_exists('tt_calculate_totals')){
            $tt_totals = tt_calculate_totals($tt_data);
        } else {
            $tt_totals = [];
        }
    }

    $uid = get_current_user_id();
    $emp_uid = intval(get_post_meta($post->ID,'employee_user_id',true));
    $is_employee_owner = ($uid && ($uid===intval($post->post_author) || ($emp_uid && $uid===$emp_uid)));

    $actions_html = '<div class="tt-actions" style="margin:12px 0;padding:10px;border:1px solid #ddd;border-radius:8px;background:#fafafa;">';
    $actions_html .= '<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">';
    $actions_html .= '<strong>Status:</strong> <span class="tt-status-badge" style="padding:2px 8px;border-radius:999px;border:1px solid #ccc;background:#fff;">'.esc_html(ucwords(str_replace('_',' ',$state))).'</span>';

    // Employee: Withdraw if submitted and not approved
    if($is_employee_owner && $state==='submitted'){
        $withdraw_url = wp_nonce_url(admin_url('admin-post.php?action=tt_employee_withdraw&timesheet_id='.$post->ID), 'tt_employee_withdraw_'.$post->ID);
        $actions_html .= ' <a class="button tt-no-print" href="'.esc_url($withdraw_url).'" onclick="return confirm(\'Withdraw submission and return to Draft?\');">Withdraw Submission</a>';
    }

    // Assigned manager/Admin: Approve + Request Changes while submitted; on an approved sheet,
    // Un-approve & Send Back (same handler, see tt_manager_action_handler).
    $changes_form = '';
    $locked_for_me = ($state === 'approved' && tt_user_can_manage_timesheet($post->ID) && !tt_user_can_unapprove($post->ID));
    if($locked_for_me){
        $lock = tt_payroll_lock_date($post->ID);
        $actions_html .= ' <span class="tt-no-print" style="color:#555;">&#128274; Locked'.($lock ? ' since '.esc_html($lock->format('M j, Y')) : '')
            .': the pay period ended more than 7 days ago. Contact an administrator if it must be corrected.</span>';
    }
    if( tt_user_can_manage_timesheet($post->ID) && in_array($state, ['submitted','approved'], true) && !$locked_for_me ){
        $is_approved = ($state === 'approved');
        // Admins can still un-approve past the payroll lock; make sure they know payroll may have used it.
        $admin_override = $is_approved && tt_is_payroll_locked($post->ID);
        if(!$is_approved){
            $approve_url = wp_nonce_url(admin_url('admin-post.php?action=tt_manager_action&do=approve&timesheet_id='.$post->ID), 'tt_manager_action_approve_'.$post->ID);
            $actions_html .= ' <a class="button button-primary tt-no-print" href="'.esc_url($approve_url).'" onclick="return confirm(\'Approve this timesheet?\');">Approve</a>';
        }
        // The manager must say what to fix; the employee makes the corrections.
        // Hidden when printing from the browser (.tt-no-print).
        $changes_form = '<details id="tt-request-changes" class="tt-no-print" style="margin-top:10px;"><summary class="button" style="display:inline-block;cursor:pointer;">'
            .($is_approved ? 'Un-approve &amp; Send Back' : 'Request Changes').'</summary>'
            .'<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:8px;"'
            .($is_approved ? ' onsubmit="return confirm(\'Withdraw your approval and send this timesheet back to the employee?\');"' : '').'>'
            .'<input type="hidden" name="action" value="tt_manager_action">'
            .'<input type="hidden" name="do" value="request_changes">'
            .'<input type="hidden" name="timesheet_id" value="'.intval($post->ID).'">'
            .wp_nonce_field('tt_manager_action_request_changes_'.$post->ID, '_wpnonce', true, false)
            .($admin_override ? '<p style="margin:0 0 6px;color:#b32d2e;"><strong>Past the payroll lock.</strong> This pay period ended more than 7 days ago and payroll has likely already used this timesheet. Only administrators can un-approve it now; coordinate any correction with payroll.</p>' : '')
            .($is_approved ? '<p style="margin:0 0 6px;">This removes your approval and both signatures. The employee gets an email with your note, makes the changes and resubmits, and then you approve it again.</p>' : '')
            .'<label for="tt-changes-note" style="display:block;font-weight:600;">What needs to change?</label>'
            .'<textarea id="tt-changes-note" name="tt_changes_note" rows="3" required style="width:100%;max-width:600px;"></textarea>'
            .'<p><button type="submit" class="button">Send back to employee</button></p>'
            .'</form></details>'
            .'<script>if(location.hash==="#tt-request-changes"){var d=document.getElementById("tt-request-changes");if(d){d.open=true;d.scrollIntoView();}}</script>';
    }

    $actions_html .= '</div>' . $changes_form;

    // Show the manager's note while the sheet is waiting on the employee's corrections.
    if($state === 'needs_changes' && ($note = tt_changes_note_html($post->ID))){
        $actions_html .= $note;
    }

    $actions_html .= '</div>';

    // The theme already prints the title as the page header, so keep this copy out of print.
    $title = '<h2 class="tt-no-print" style="margin-top:0;">'.esc_html(get_the_title($post)).'</h2>';
    $table_html = function_exists('tt_build_timesheet_html') ? tt_build_timesheet_html($tt_data, $tt_totals) : '';
    if(!$table_html){
        // Fallback: show raw JSON if builder missing (should not happen)
        $table_html = '<pre>'.esc_html(wp_json_encode($tt_data)).'</pre>';
    }

    $sig_html = function_exists('tt_build_signature_block') ? tt_build_signature_block( get_the_ID() ) : '';

    // History (website only; hidden from print and not in the PDF). Anyone who reached this
    // page passed tt_user_can_view_timesheet: the employee, their manager, or an admin.
    $history_html = tt_audit_history_html($post->ID);

    return tt_render_nav_bar('') . $actions_html . $title . $table_html . $sig_html . $history_html;
}



// === Manager mapping (employee -> manager) stored on user meta: tt_manager_user_id ===
add_action('show_user_profile','tt_user_profile_manager_field');
add_action('edit_user_profile','tt_user_profile_manager_field');
function tt_user_profile_manager_field($user){
    if(!current_user_can('manage_options')) return; // only admins set mapping
    $current = intval(get_user_meta($user->ID,'tt_manager_user_id',true));
    $managers = get_users(['role__in'=>['administrator','editor'], 'orderby'=>'display_name','order'=>'ASC']);
    echo '<h3>Time Tracker</h3>';
    echo '<table class="form-table"><tr><th><label for="tt_manager_user_id">Manager</label></th><td>';
    echo '<select name="tt_manager_user_id" id="tt_manager_user_id">';
    echo '<option value="0">— None —</option>';
    foreach($managers as $m){
        printf('<option value="%d" %s>%s</option>', intval($m->ID), selected($current, intval($m->ID), false), esc_html($m->display_name));
    }
    echo '</select>';
    echo '<p class="description">Assign a manager for this employee (used for approvals).</p>';
    echo '</td></tr></table>';
}
add_action('personal_options_update','tt_user_profile_manager_field_save');
add_action('edit_user_profile_update','tt_user_profile_manager_field_save');
function tt_user_profile_manager_field_save($user_id){
    if(!current_user_can('manage_options')) return;
    $old_mgr = intval(get_user_meta($user_id,'tt_manager_user_id',true));
    $new_mgr = intval($_POST['tt_manager_user_id'] ?? 0);
    update_user_meta($user_id,'tt_manager_user_id', $new_mgr);
    if($old_mgr !== $new_mgr){
        tt_audit_log('manager_changed', 0, [
            'from_id' => $old_mgr, 'from_name' => $old_mgr ? tt_user_display_name($old_mgr, "User #$old_mgr") : '',
            'to_id'   => $new_mgr, 'to_name'   => $new_mgr ? tt_user_display_name($new_mgr, "User #$new_mgr") : '',
        ], $user_id);
    }
}



// === Employee + Manager actions ===
add_action('admin_post_tt_employee_withdraw','tt_employee_withdraw_submission');
function tt_employee_withdraw_submission(){
    if(!is_user_logged_in()) wp_die('Not logged in');
    $tsid = intval($_GET['timesheet_id'] ?? 0);
    if(!$tsid) wp_die('Missing timesheet');
    if(!wp_verify_nonce($_GET['_wpnonce'] ?? '', 'tt_employee_withdraw_'.$tsid)) wp_die('Security check failed');
    $p = get_post($tsid);
    if(!$p || $p->post_type!=='timesheet') wp_die('Not found');
    $uid = get_current_user_id();
    $emp_uid = intval(get_post_meta($tsid,'employee_user_id',true));
    if(intval($p->post_author)!==$uid && $emp_uid!==$uid) wp_die('Not allowed');
    $state = get_post_meta($tsid,'tt_state',true);
    if($state === 'approved') wp_die('Already approved; cannot withdraw.');
    if($state !== 'submitted') wp_die('Only submitted timesheets can be withdrawn.');
    update_post_meta($tsid,'tt_state','draft');
    // Clear signatures — employee will re-certify when they resubmit
    delete_post_meta($tsid, 'tt_employee_signed');
    delete_post_meta($tsid, 'tt_employee_signed_at');
    delete_post_meta($tsid, 'tt_employee_signed_by');
    tt_audit_log('withdrawn', $tsid);
    // keep post published so manager can still access history if needed
    wp_safe_redirect(wp_get_referer() ?: get_permalink($tsid));
    exit;
}

add_action('admin_post_tt_manager_action','tt_manager_action_handler');
function tt_manager_action_handler(){
    if(!is_user_logged_in()) wp_die('Not logged in');
    // Approve is a GET link; Request Changes is a POST form carrying the manager's note.
    $tsid = intval($_REQUEST['timesheet_id'] ?? 0);
    $action = sanitize_text_field($_REQUEST['do'] ?? '');
    if(!$tsid || !$action) wp_die('Missing data');
    $_nonce = $_REQUEST['_wpnonce'] ?? '';
    $nonce_ok = wp_verify_nonce($_nonce, 'tt_manager_action_'.$action.'_'.$tsid) || wp_verify_nonce($_nonce, 'tt_manager_action_'.$tsid);
    if(!$nonce_ok) wp_die('Security check failed');
    $p = get_post($tsid);
    if(!$p || $p->post_type!=='timesheet') wp_die('Not found');
    $uid = get_current_user_id();
    if(!tt_user_can_manage_timesheet($tsid)) wp_die('Not allowed');
    // Approve needs a submitted sheet (a draft or needs_changes sheet has no current employee
    // signature). Sending back also works on an approved sheet, so a manager can undo an
    // approval made by mistake: it clears the approval and returns the sheet to the employee.
    $state_before = get_post_meta($tsid,'tt_state',true);
    if($action === 'approve' && $state_before !== 'submitted') wp_die('Only submitted timesheets can be approved.');
    if($action === 'request_changes' && !in_array($state_before, ['submitted','approved'], true)) wp_die('Only submitted or approved timesheets can be sent back.');
    // Payroll lock: past it, only an admin can un-approve.
    if($action === 'request_changes' && $state_before === 'approved' && !tt_user_can_unapprove($tsid)){
        wp_die('This timesheet is locked: its pay period ended more than 7 days ago and payroll has likely used it. Contact an administrator if it must be corrected.', 'Timesheet locked', ['response' => 403]);
    }

    if($action === 'approve'){
        update_post_meta($tsid,'tt_state','approved');
        // Record manager signature
        update_post_meta($tsid, 'tt_manager_signed',    1);
        update_post_meta($tsid, 'tt_manager_signed_at', current_time('mysql', true)); // UTC
        update_post_meta($tsid, 'tt_manager_signed_by', $uid);
        $flags = tt_signoff_flags($tsid);
        tt_audit_log('approved', $tsid, array_filter([
            'self_approved' => $flags['self_approved'],
            'same_person'   => $flags['same_person'],
            'total'         => tt_audit_total(get_post_meta($tsid, 'tt_totals', true)),
        ], function($v){ return $v !== false; }));
        tt_notify_employee_approved($tsid);
        tt_notify_approval_watchers($tsid);
    } elseif($action === 'request_changes'){
        $note = sanitize_textarea_field(wp_unslash($_POST['tt_changes_note'] ?? ''));
        if($note === ''){
            wp_die('Please say what needs to change. <a href="'.esc_url(get_permalink($tsid).'#tt-request-changes').'">Back to the timesheet</a>', 'Note required', ['response' => 400]);
        }
        update_post_meta($tsid,'tt_state','needs_changes');
        update_post_meta($tsid,'tt_changes_note', $note);
        update_post_meta($tsid,'tt_changes_requested_by', $uid);
        update_post_meta($tsid,'tt_changes_requested_at', current_time('mysql', true)); // UTC
        // Clear both signatures — employee must re-certify after making changes
        delete_post_meta($tsid, 'tt_employee_signed');
        delete_post_meta($tsid, 'tt_employee_signed_at');
        delete_post_meta($tsid, 'tt_employee_signed_by');
        delete_post_meta($tsid, 'tt_manager_signed');
        delete_post_meta($tsid, 'tt_manager_signed_at');
        delete_post_meta($tsid, 'tt_manager_signed_by');
        $audit = ['note' => $note];
        if($state_before === 'approved' && tt_is_payroll_locked($tsid)) $audit['after_lock'] = true; // an admin override
        tt_audit_log($state_before === 'approved' ? 'unapproved' : 'changes_requested', $tsid, $audit);
        tt_notify_employee_changes_requested($tsid, $note, $state_before === 'approved');
        if($state_before === 'approved') tt_notify_approval_watchers_withdrawn($tsid, $note);
    } else {
        wp_die('Unknown action');
    }

    wp_safe_redirect(wp_get_referer() ?: get_permalink($tsid));
    exit;
}

/** The manager's latest "Request Changes" note as a notice box, or '' if none. */
function tt_changes_note_html($tsid){
    $note = get_post_meta($tsid, 'tt_changes_note', true);
    if($note === '' || $note === false) return '';
    $by = get_userdata(intval(get_post_meta($tsid, 'tt_changes_requested_by', true)));
    $at = DateTime::createFromFormat('Y-m-d H:i:s', (string)get_post_meta($tsid, 'tt_changes_requested_at', true), new DateTimeZone('UTC'));
    if($at) $at->setTimezone(new DateTimeZone('America/New_York'));
    $who = 'Changes requested' . ($by ? ' by '.$by->display_name : '') . ($at ? ' on '.$at->format('M j, Y \a\t g:i A') : '');
    return '<div class="tt-changes-note" style="margin-top:10px;padding:10px;border-left:4px solid #d63638;background:#fff;">'
        .'<strong>'.esc_html($who).':</strong><br>'.nl2br(esc_html($note)).'</div>';
}



// =============================================================================
// === EMAIL NOTIFICATIONS ======================================================
// =============================================================================
// Plain-text emails sent through wp_mail (delivered by WP Mail SMTP on the live site).
// A failed send never blocks the action that triggered it, and nobody is emailed about
// their own action (e.g. a manager filling in a sheet for their employee).

/** Sender for Time Tracker emails; must be the account WP Mail SMTP is authenticated as. */
function tt_mail_from() {
    return apply_filters('tt_mail_from', 'Ohio Arts Council Time Tracker <communications@ohioartscouncil.org>');
}

/** Email one user. Returns false (without erroring) if they have no address or it's the current user. */
function tt_send_mail($user_id, $subject, $body) {
    $user = get_userdata(intval($user_id));
    if (!$user || !is_email($user->user_email)) return false;
    if (intval($user_id) === get_current_user_id()) return false;
    $headers = ['From: ' . tt_mail_from(), 'Content-Type: text/plain; charset=UTF-8'];
    return wp_mail($user->user_email, $subject, $body, $headers);
}

/** "11/1/2026 - 11/14/2026" for a timesheet, or its title if the period is unknown. */
function tt_period_label($tsid) {
    $start = get_post_meta($tsid, 'tt_period_start', true);
    $dt = $start ? DateTime::createFromFormat('Y-m-d', $start) : false;
    if (!$dt) return get_the_title($tsid);
    $end = (clone $dt)->modify('+13 days');
    return $dt->format('n/j/Y') . ' - ' . $end->format('n/j/Y');
}

/** The employee a timesheet belongs to (user ID). */
function tt_timesheet_employee_id($tsid) {
    return intval(get_post_meta($tsid, 'employee_user_id', true)) ?: intval(get_post_field('post_author', $tsid));
}

/** Display name for a user ID, with a fallback. */
function tt_user_display_name($uid, $fallback = 'Your manager') {
    $u = $uid ? get_userdata(intval($uid)) : null;
    return $u ? $u->display_name : $fallback;
}

/** To the employee's assigned manager: a timesheet is waiting for approval. */
function tt_notify_manager_submitted($tsid, $employee_uid) {
    $manager_id = intval(get_user_meta($employee_uid, 'tt_manager_user_id', true));
    if (!$manager_id) return false; // no manager assigned; admins still see it on the dashboard
    $employee = tt_user_display_name($employee_uid, 'An employee');
    $period   = tt_period_label($tsid);
    $totals   = get_post_meta($tsid, 'tt_totals', true);
    $hours    = number_format(floatval(is_array($totals) ? ($totals['grand_total'] ?? 0) : 0), 2);

    $subject = "Timesheet submitted: $employee, $period";
    $body = "Hello " . tt_user_display_name($manager_id, 'there') . ",\n\n"
        . "$employee submitted their timesheet for $period and it's waiting for your approval.\n\n"
        . "Total hours: $hours\n\n"
        . "Review it, then approve it or request changes:\n" . get_permalink($tsid) . "\n\n"
        . "All of your team's timesheets are on the Manager Dashboard:\n" . tt_manager_dashboard_url() . "\n";
    return tt_send_mail($manager_id, $subject, $body);
}

/**
 * To the employee: their manager (or an admin's edit) sent the sheet back, with the note.
 * $was_approved: the sheet had been approved, so say the approval was withdrawn.
 */
function tt_notify_employee_changes_requested($tsid, $note, $was_approved = false) {
    $employee_uid = tt_timesheet_employee_id($tsid);
    $period   = tt_period_label($tsid);
    $reviewer = tt_user_display_name(get_current_user_id());
    $fix_url  = add_query_arg(['pay_period' => get_post_meta($tsid, 'tt_period_start', true), 'timesheet_id' => $tsid], home_url('/'));

    $subject = $was_approved
        ? "Approval withdrawn: changes needed on your timesheet for $period"
        : "Changes requested on your timesheet for $period";
    $body = "Hello " . tt_user_display_name($employee_uid, 'there') . ",\n\n"
        . ($was_approved
            ? "$reviewer withdrew their approval of your timesheet for $period and sent it back to you for changes:\n\n"
            : "$reviewer sent your timesheet for $period back to you for changes:\n\n")
        . $note . "\n\n"
        . "Make the corrections, check the certification box and submit it again:\n" . $fix_url . "\n";
    return tt_send_mail($employee_uid, $subject, $body);
}

/** To the employee: their timesheet was approved. */
function tt_notify_employee_approved($tsid) {
    $employee_uid = tt_timesheet_employee_id($tsid);
    $period   = tt_period_label($tsid);
    $approver = tt_user_display_name(get_post_meta($tsid, 'tt_manager_signed_by', true));

    $subject = "Your timesheet for $period was approved";
    $body = "Hello " . tt_user_display_name($employee_uid, 'there') . ",\n\n"
        . "$approver approved your timesheet for $period. No action is needed.\n\n"
        . "View it:\n" . get_permalink($tsid) . "\n";
    return tt_send_mail($employee_uid, $subject, $body);
}

/** To each user picked under Settings → Notify on approval (e.g. HR): a timesheet was approved. */
function tt_notify_approval_watchers($tsid) {
    $watchers = tt_approval_notify_user_ids();
    if (!$watchers) return;
    $employee_uid = tt_timesheet_employee_id($tsid);
    $employee = tt_user_display_name($employee_uid, 'An employee');
    $period   = tt_period_label($tsid);
    $approver = tt_user_display_name(get_post_meta($tsid, 'tt_manager_signed_by', true), 'A manager');
    $totals   = get_post_meta($tsid, 'tt_totals', true);
    $col      = is_array($totals) && is_array($totals['by_column'] ?? null) ? $totals['by_column'] : [];
    $fmt      = function ($k) use ($col) { return number_format(floatval($col[$k] ?? 0), 2); };

    $lines = '';
    foreach (['reg' => 'Regular', 'vac' => 'Vacation', 'sick' => 'Sick', 'pers' => 'Personal',
              'hol' => 'Holiday', 'unp' => 'Unpaid', 'ot' => 'Comp Time used'] as $k => $label) {
        if ($k === 'reg' || floatval($col[$k] ?? 0) != 0) $lines .= sprintf("  %-16s %s\n", $label . ':', $fmt($k));
    }
    $lines .= sprintf("  %-16s %s\n", 'Total:', number_format(floatval(is_array($totals) ? ($totals['grand_total'] ?? 0) : 0), 2));
    $comp = floatval(is_array($totals) ? ($totals['comp'] ?? 0) : 0);
    if ($comp > 0) $lines .= sprintf("  %-16s %s\n", 'Comp Time earned:', number_format($comp, 2));

    $subject = "Timesheet approved: $employee, $period";
    foreach ($watchers as $uid) {
        if ($uid === $employee_uid) continue; // they already get the employee's own email
        $body = "Hello " . tt_user_display_name($uid, 'there') . ",\n\n"
            . "$approver approved $employee's timesheet for $period.\n\n"
            . "Hours:\n" . $lines . "\n"
            . "View it:\n" . get_permalink($tsid) . "\n";
        tt_send_mail($uid, $subject, $body);
    }
}

/**
 * To the same users (Settings → Notify on approval): an approved timesheet was sent back to
 * the employee, so the hours they were told about may change. Sent on any withdrawal, by a
 * manager or an admin, before or after the payroll lock.
 */
function tt_notify_approval_watchers_withdrawn($tsid, $note) {
    $watchers = tt_approval_notify_user_ids();
    if (!$watchers) return;
    $employee_uid = tt_timesheet_employee_id($tsid);
    $employee = tt_user_display_name($employee_uid, 'An employee');
    $period   = tt_period_label($tsid);
    $by       = tt_user_display_name(get_current_user_id(), 'A manager');
    $locked   = tt_is_payroll_locked($tsid)
        ? "Note: this pay period is past the payroll lock, so payroll may already have used the approved hours.\n\n"
        : '';

    $subject = "Approval withdrawn: $employee, $period";
    foreach ($watchers as $uid) {
        if ($uid === $employee_uid) continue; // they already get the employee's own email
        $body = "Hello " . tt_user_display_name($uid, 'there') . ",\n\n"
            . "$by withdrew the approval of $employee's timesheet for $period and sent it back to them for changes. "
            . "Don't rely on the hours from the earlier approval email; you'll get a new one when it's approved again.\n\n"
            . "Reason given:\n" . $note . "\n\n"
            . $locked
            . "View it:\n" . get_permalink($tsid) . "\n";
        tt_send_mail($uid, $subject, $body);
    }
}



// Manager Inbox (shortcode)
add_shortcode('manager_timesheets','tt_manager_inbox_shortcode');
function tt_manager_inbox_shortcode($atts=[]){
    if(!is_user_logged_in()){
        $login_url = wp_login_url(get_permalink());
        return '<p><strong>Please log in.</strong> <a href="'.esc_url($login_url).'">Log in</a></p>';
    }
    $uid = get_current_user_id();
    // Find employees assigned to this manager
    $emps = get_users([
        'meta_key' => 'tt_manager_user_id',
        'meta_value' => $uid,
        'fields' => 'ID',
        'number' => 999,
    ]);
    if(empty($emps)) return '<p>No employees assigned.</p>';

    $q = new WP_Query([
        'post_type' => 'timesheet',
        'post_status' => ['publish','draft'],
        'posts_per_page' => 50,
        'meta_query' => [
            ['key'=>'tt_state','value'=>'submitted','compare'=>'='],
            ['key'=>'employee_user_id','value'=>$emps,'compare'=>'IN'],
        ],
        'orderby' => 'modified',
        'order' => 'DESC',
    ]);

    ob_start();
    echo '<h3>Manager Inbox</h3>';
    if(!$q->have_posts()){
        echo '<p>No submitted timesheets waiting for approval.</p>';
        return ob_get_clean();
    }
    echo '<table class="widefat striped"><thead><tr><th>Employee</th><th>Pay Period</th><th>Status</th><th>Last Updated</th><th>Actions</th></tr></thead><tbody>';
    while($q->have_posts()){ $q->the_post();
        $id = get_the_ID();
        $emp_uid = intval(get_post_meta($id,'employee_user_id',true));
        $emp = $emp_uid ? get_user_by('id',$emp_uid) : null;
        $start = get_post_meta($id,'tt_period_start',true);
        $end='';
        if($start){ $dt=DateTime::createFromFormat('Y-m-d',$start); if($dt){ $dt->modify('+13 days'); $end=$dt->format('Y-m-d'); } }
        $state = get_post_meta($id,'tt_state',true);
        $approve_url = wp_nonce_url(admin_url('admin-post.php?action=tt_manager_action&do=approve&timesheet_id='.$id), 'tt_manager_action_approve_'.$id);
        $chg_url = get_permalink($id).'#tt-request-changes'; // note form lives on the timesheet page
        echo '<tr>';
        echo '<td>'.esc_html($emp ? $emp->display_name : '—').'</td>';
        echo '<td>'.esc_html($start ? ($start.' – '.$end) : get_the_title()).'</td>';
        echo '<td>'.esc_html($state).'</td>';
        echo '<td>'.esc_html(get_the_modified_date('Y-m-d g:ia')).'</td>';
        echo '<td><a class="button" href="'.esc_url(get_permalink($id)).'">View</a> ';
        echo '<a class="button button-primary" href="'.esc_url($approve_url).'">Approve</a> ';
        echo '<a class="button" href="'.esc_url($chg_url).'">Request Changes</a></td>';
        echo '</tr>';
    }
    wp_reset_postdata();
    echo '</tbody></table>';
    return ob_get_clean();
}

// WP-Admin submenu for managers
add_action('admin_menu','tt_add_manager_inbox_menu');
function tt_add_manager_inbox_menu(){
    add_submenu_page('edit.php?post_type=timesheet','Manager Inbox','Manager Inbox','read','tt-manager-inbox','tt_manager_inbox_admin_page');
}
function tt_manager_inbox_admin_page(){
    if(!is_user_logged_in()) return;
    echo '<div class="wrap">';
    echo do_shortcode('[manager_timesheets]');
    echo '</div>';
}


// =============================================================================
// === USER ROLES: Custom 'tt_manager' Role ====================================
// =============================================================================

register_activation_hook(__FILE__, 'tt_add_manager_role');
function tt_add_manager_role() {
    // Remove first to avoid stale capability sets on re-activation
    remove_role('tt_manager');
    add_role('tt_manager', 'Timesheet Manager', [
        'read'                   => true,
        'edit_posts'             => false,
        'delete_posts'           => false,
        // Custom caps used by this plugin
        'tt_view_team_timesheets'   => true,
        'tt_approve_timesheets'     => true,
    ]);
}

// Also register the role on init in case it was removed or plugin was updated
add_action('init', 'tt_ensure_manager_role');
function tt_ensure_manager_role() {
    if (!get_role('tt_manager')) {
        tt_add_manager_role();
    }
}

register_deactivation_hook(__FILE__, 'tt_remove_manager_role');
function tt_remove_manager_role() {
    remove_role('tt_manager');
}

/**
 * Central capability check: can this user act as a manager?
 * True for admins, editors (legacy), and our new tt_manager role.
 */
function tt_user_is_manager($user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    $user = get_userdata($user_id);
    if (!$user) return false;
    return (
        user_can($user_id, 'manage_options') ||
        user_can($user_id, 'edit_others_posts') ||
        in_array('tt_manager', (array)$user->roles, true)
    );
}

/**
 * A manager can approve/edit if they are the assigned manager for the employee
 * or if they are a site admin.
 */
function tt_user_can_manage_timesheet($timesheet_id, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    if (user_can($user_id, 'manage_options')) return true;
    $emp_uid    = intval(get_post_meta($timesheet_id, 'employee_user_id', true));
    $manager_id = $emp_uid ? intval(get_user_meta($emp_uid, 'tt_manager_user_id', true)) : 0;
    return ($manager_id && $manager_id === $user_id);
}

/**
 * Payroll lock: once a pay period has been over for 7 full days (filter: tt_payroll_lock_days),
 * payroll has likely used its approved sheets, so managers can no longer un-approve them.
 * Admins still can. Returns the first locked day (Eastern, midnight), or null if the sheet has no period.
 * Example: period ends Sat 11/14 → locked from Sun 11/22.
 */
function tt_payroll_lock_date($tsid) {
    $start = get_post_meta($tsid, 'tt_period_start', true);
    $dt = $start ? DateTime::createFromFormat('!Y-m-d', $start, new DateTimeZone('America/New_York')) : false;
    if (!$dt) return null;
    $days = max(0, intval(apply_filters('tt_payroll_lock_days', 7)));
    return $dt->modify('+' . (13 + $days + 1) . ' days');
}

function tt_is_payroll_locked($tsid) {
    $lock = tt_payroll_lock_date($tsid);
    return $lock && new DateTime('now', new DateTimeZone('America/New_York')) >= $lock;
}

/** Can this user un-approve (send back) this approved sheet? Managers only until the payroll lock; admins always. */
function tt_user_can_unapprove($tsid, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!tt_user_can_manage_timesheet($tsid, $user_id)) return false;
    return !tt_is_payroll_locked($tsid) || user_can($user_id, 'manage_options');
}

/**
 * Can this user fill in timesheets on behalf of other employees (i.e. see the
 * Employee dropdown)? Admins and the tt_manager role only — not editors.
 */
function tt_user_can_choose_employee($user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    if (!$user_id) return false;
    if (user_can($user_id, 'manage_options')) return true;
    $user = get_userdata($user_id);
    return $user && in_array('tt_manager', (array)$user->roles, true);
}

/**
 * Can this user save/load the timesheet of $target_uid? Everyone can for themselves;
 * admins for anyone; a tt_manager only for employees assigned to them.
 */
function tt_user_can_file_for($target_uid, $user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    $target_uid = intval($target_uid);
    if (!$user_id || !$target_uid) return false;
    if ($target_uid === $user_id) return true;
    if (!tt_user_can_choose_employee($user_id) || !get_userdata($target_uid)) return false;
    if (user_can($user_id, 'manage_options')) return true;
    return intval(get_user_meta($target_uid, 'tt_manager_user_id', true)) === $user_id;
}

/**
 * Find the timesheet belonging to $target_uid for the pay period starting $period_start.
 * A $preferred_id is used if it belongs to that employee and period; otherwise falls
 * back to the employee+period lookup. Returns 0 if none exists.
 */
function tt_find_timesheet_for($target_uid, $period_start, $preferred_id = 0) {
    $preferred_id = intval($preferred_id);
    if ($preferred_id) {
        $p = get_post($preferred_id);
        if ($p && $p->post_type === 'timesheet') {
            $owner = intval(get_post_meta($preferred_id, 'employee_user_id', true)) ?: intval($p->post_author);
            if ($owner === intval($target_uid) && get_post_meta($preferred_id, 'tt_period_start', true) === $period_start) {
                return $preferred_id;
            }
        }
    }
    $ids = get_posts([
        'post_type'      => 'timesheet',
        'author'         => intval($target_uid),
        'post_status'    => ['draft','publish'],
        'posts_per_page' => 1,
        'orderby'        => 'modified',
        'order'          => 'DESC',
        'meta_key'       => 'tt_period_start',
        'meta_value'     => $period_start,
        'fields'         => 'ids',
    ]);
    return $ids ? intval($ids[0]) : 0;
}

/**
 * Is this a front-end-only manager — the tt_manager role without any editing rights
 * (i.e. not also an admin/editor)? These users are kept out of wp-admin entirely.
 */
function tt_is_frontend_only_manager($user_id = null) {
    if (!$user_id) $user_id = get_current_user_id();
    $user = $user_id ? get_userdata($user_id) : null;
    return $user && in_array('tt_manager', (array)$user->roles, true) && !user_can($user_id, 'edit_posts');
}

// Keep tt_managers out of wp-admin: everything they need is on the front-end Manager
// Dashboard. admin-post.php (approve / request changes) and admin-ajax.php still work.
add_action('admin_init', 'tt_manager_block_wp_admin');
function tt_manager_block_wp_admin() {
    global $pagenow;
    if (wp_doing_ajax() || $pagenow === 'admin-post.php') return;
    if (!tt_is_frontend_only_manager()) return;
    wp_safe_redirect(tt_manager_dashboard_url());
    exit;
}

// No WordPress toolbar for them on the front end either (it links into wp-admin).
add_filter('show_admin_bar', function($show) {
    return tt_is_frontend_only_manager() ? false : $show;
});

// After login, send them to the Manager Dashboard instead of wp-admin.
add_filter('login_redirect', function($redirect_to, $requested, $user) {
    if (!($user instanceof WP_User) || !tt_is_frontend_only_manager($user->ID)) return $redirect_to;
    if (!$redirect_to || strpos($redirect_to, admin_url()) === 0) return tt_manager_dashboard_url();
    return $redirect_to;
}, 10, 3);


// =============================================================================
// === ADMIN: Assign Manager role users as managers on user profile =============
// =============================================================================

// Extend the manager dropdown to include tt_manager role users (not just editors/admins):
// override the managers query in the original profile field to include tt_manager role
add_filter('pre_get_users', 'tt_expand_manager_query');
function tt_expand_manager_query($query) {
    // Only intercept the specific query in tt_user_profile_manager_field
    // We detect it by checking role__in contains 'administrator'
    if (!is_admin()) return $query;
    $role_in = $query->get('role__in');
    if (is_array($role_in) && in_array('administrator', $role_in, true) && in_array('editor', $role_in, true)) {
        $query->set('role__in', ['administrator', 'editor', 'tt_manager']);
    }
    return $query;
}


// =============================================================================
// === MANAGER DASHBOARD: Full history view with filters =======================
// =============================================================================

// Replace the old manager inbox admin page with a richer one
remove_action('admin_menu', 'tt_add_manager_inbox_menu'); // remove old registration

/** Front-end Manager Dashboard page (the [tt_manager_dashboard] shortcode), set in Timesheets → Settings. */
function tt_manager_dashboard_url() {
    return get_option('tt_manager_dashboard_url', '') ?: home_url('/manager-dashboard/');
}

/** wp-admin copy of the Manager Dashboard, for admins/editors who are also managers. */
function tt_manager_admin_dashboard_url() {
    return admin_url('admin.php?page=tt-manager-inbox');
}

add_action('admin_menu', 'tt_add_manager_inbox_menu_v2');
function tt_add_manager_inbox_menu_v2() {
    // Only admins/editors who manage people. tt_managers never use wp-admin (see tt_manager_block_wp_admin).
    if (!tt_user_is_manager() || !current_user_can('edit_posts')) return;
    $parent = 'edit.php?post_type=timesheet';
    add_submenu_page($parent, 'Manager Dashboard', 'Manager Dashboard', 'read', 'tt-manager-inbox', 'tt_manager_dashboard_page');
    add_submenu_page($parent, 'My Team', 'My Team', 'read', 'tt-team-roster', 'tt_team_roster_page');
}

// Front-end Manager Dashboard: team timesheets with filters, plus the team roster.
add_shortcode('tt_manager_dashboard', 'tt_manager_dashboard_shortcode');
function tt_manager_dashboard_shortcode() {
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    if (!is_user_logged_in()) {
        return '<p><strong>Please log in.</strong> <a href="'.esc_url(wp_login_url(get_permalink())).'">Log in</a></p>';
    }
    if (!tt_user_is_manager()) {
        return '<p>This page is for timesheet managers.</p>';
    }
    $here = get_permalink() ?: tt_manager_dashboard_url();
    return tt_render_nav_bar('manager')
        . tt_render_manager_dashboard($here)
        . tt_render_team_roster($here)
        . '<p style="margin-top:24px;"><a href="'.esc_url(wp_lostpassword_url()).'">Change my password</a></p>';
}

// wp-admin page (admins/editors only; tt_managers use the front-end [tt_manager_dashboard]).
function tt_manager_dashboard_page() {
    echo '<div class="wrap">';
    echo tt_user_is_manager() ? tt_render_manager_dashboard(tt_manager_admin_dashboard_url()) : '<p>You do not have permission to view this page.</p>';
    echo '</div>';
}

/**
 * Manager Dashboard body (filters, status counts, team timesheets). Shared by the
 * wp-admin page and the front-end shortcode. $base_url is the page it's rendered on.
 */
function tt_render_manager_dashboard($base_url) {
    ob_start();
    $uid = get_current_user_id();
    $is_admin = current_user_can('manage_options');

    // Find employees this manager is responsible for
    if ($is_admin) {
        // Admins can see all employees
        $emp_ids = get_users(['fields' => 'ID', 'number' => 999]);
    } else {
        $emp_ids = get_users([
            'meta_key'   => 'tt_manager_user_id',
            'meta_value' => $uid,
            'fields'     => 'ID',
            'number'     => 999,
        ]);
    }

    // --- Filter values ---
    $filter_emp    = intval($_GET['filter_emp']    ?? 0);
    $filter_status = sanitize_text_field($_GET['filter_status'] ?? '');
    $filter_from   = sanitize_text_field($_GET['filter_from']   ?? '');
    $filter_to     = sanitize_text_field($_GET['filter_to']     ?? '');

    // Build meta_query
    $meta_query = [['key' => 'employee_user_id', 'value' => empty($emp_ids) ? [0] : $emp_ids, 'compare' => 'IN']];
    if ($filter_status) {
        $meta_query[] = ['key' => 'tt_state', 'value' => $filter_status, 'compare' => '='];
    }
    if ($filter_from) {
        $meta_query[] = ['key' => 'tt_period_start', 'value' => $filter_from, 'compare' => '>=', 'type' => 'DATE'];
    }
    if ($filter_to) {
        $meta_query[] = ['key' => 'tt_period_start', 'value' => $filter_to, 'compare' => '<=', 'type' => 'DATE'];
    }
    if ($filter_emp && in_array($filter_emp, array_map('intval', $emp_ids))) {
        // Replace the broad employee filter with a single-employee filter
        $meta_query[0] = ['key' => 'employee_user_id', 'value' => $filter_emp, 'compare' => '='];
    }

    $per_page = 20;
    $paged    = max(1, intval($_GET['ts_paged'] ?? 1));

    $q = new WP_Query([
        'post_type'      => 'timesheet',
        'post_status'    => ['publish', 'draft'],
        'posts_per_page' => $per_page,
        'paged'          => $paged,
        'meta_query'     => $meta_query,
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ]);

    // Build employee list for filter dropdown
    $emp_users = [];
    foreach ((array)$emp_ids as $eid) {
        $u = get_userdata(intval($eid));
        if ($u) $emp_users[] = $u;
    }
    usort($emp_users, fn($a, $b) => strcmp($a->display_name, $b->display_name));

    $status_labels = [
        ''              => 'All Statuses',
        'draft'         => 'Draft',
        'submitted'     => 'Submitted',
        'needs_changes' => 'Needs Changes',
        'approved'      => 'Approved',
    ];

    $current_url = $base_url;
    // A GET form drops the action URL's query string, so carry it (e.g. page=, page_id=) as hidden fields.
    $base_args = [];
    parse_str((string)parse_url($base_url, PHP_URL_QUERY), $base_args);
    ?>
    <div id="tt-manager-dashboard">
        <h2>Manager Dashboard</h2>

        <?php // ---- Filters ---- ?>
        <form method="GET" action="<?php echo esc_url($current_url); ?>" style="margin:16px 0 20px; display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;">
            <?php foreach ($base_args as $k => $v): if (is_string($v)): ?>
                <input type="hidden" name="<?php echo esc_attr($k); ?>" value="<?php echo esc_attr($v); ?>">
            <?php endif; endforeach; ?>

            <?php if (count($emp_users) > 1): ?>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:3px;">Employee</label>
                <select name="filter_emp">
                    <option value="">All Employees</option>
                    <?php foreach ($emp_users as $eu): ?>
                        <option value="<?php echo intval($eu->ID); ?>" <?php selected($filter_emp, $eu->ID); ?>>
                            <?php echo esc_html($eu->display_name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div>
                <label style="display:block;font-weight:600;margin-bottom:3px;">Status</label>
                <select name="filter_status">
                    <?php foreach ($status_labels as $val => $lbl): ?>
                        <option value="<?php echo esc_attr($val); ?>" <?php selected($filter_status, $val); ?>>
                            <?php echo esc_html($lbl); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label style="display:block;font-weight:600;margin-bottom:3px;">Period Start From</label>
                <input type="date" name="filter_from" value="<?php echo esc_attr($filter_from); ?>">
            </div>

            <div>
                <label style="display:block;font-weight:600;margin-bottom:3px;">Period Start To</label>
                <input type="date" name="filter_to" value="<?php echo esc_attr($filter_to); ?>">
            </div>

            <div>
                <button type="submit" class="button button-primary">Filter</button>
                <a href="<?php echo esc_url($current_url); ?>" class="button" style="margin-left:4px;">Reset</a>
            </div>
        </form>

        <?php // ---- Summary cards ---- ?>
        <?php
        // Quick counts across ALL this manager's employees (unfiltered)
        $all_q = new WP_Query([
            'post_type'      => 'timesheet',
            'post_status'    => ['publish', 'draft'],
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [['key' => 'employee_user_id', 'value' => empty($emp_ids) ? [0] : $emp_ids, 'compare' => 'IN']],
        ]);
        $counts = ['submitted' => 0, 'needs_changes' => 0, 'approved' => 0, 'draft' => 0];
        foreach ($all_q->posts as $pid) {
            $s = get_post_meta($pid, 'tt_state', true) ?: 'draft';
            if (isset($counts[$s])) $counts[$s]++;
        }
        ?>
        <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;">
            <?php
            $card_colors = ['submitted'=>'#2271b1','needs_changes'=>'#d63638','approved'=>'#00a32a','draft'=>'#787c82'];
            $card_labels = ['submitted'=>'Awaiting Approval','needs_changes'=>'Needs Changes','approved'=>'Approved','draft'=>'Draft'];
            foreach ($counts as $s => $c):
                $active = ($filter_status === $s) ? 'outline:3px solid #000;' : '';
                $link = add_query_arg(['filter_status' => $s], $current_url);
            ?>
            <a href="<?php echo esc_url($link); ?>" style="text-decoration:none;">
                <div style="background:<?php echo $card_colors[$s]; ?>;color:#fff;border-radius:8px;padding:14px 22px;min-width:130px;text-align:center;<?php echo $active; ?>">
                    <div style="font-size:28px;font-weight:700;line-height:1;"><?php echo intval($c); ?></div>
                    <div style="font-size:12px;margin-top:4px;"><?php echo esc_html($card_labels[$s]); ?></div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>

        <?php // ---- Results table ---- ?>
        <?php if (empty($emp_ids)): ?>
            <div class="notice notice-warning inline"><p>No employees are assigned to you yet. Ask an admin to assign employees on their user profile pages.</p></div>
        <?php elseif (!$q->have_posts()): ?>
            <p>No timesheets found matching your filters.</p>
        <?php else: ?>
        <table class="wp-list-table widefat fixed striped" id="tt-manager-table">
            <thead>
                <tr>
                    <th style="width:160px;">Employee</th>
                    <th style="width:200px;">Pay Period</th>
                    <th style="width:110px;">Status</th>
                    <th style="width:80px;">Reg Hrs</th>
                    <th style="width:70px;">PTO</th>
                    <th style="width:80px;">Total Hrs</th>
                    <th style="width:150px;">Last Updated</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($q->have_posts()): $q->the_post();
                $tsid     = get_the_ID();
                $emp_uid  = intval(get_post_meta($tsid, 'employee_user_id', true));
                $emp_u    = $emp_uid ? get_userdata($emp_uid) : null;
                $start    = get_post_meta($tsid, 'tt_period_start', true);
                $state    = get_post_meta($tsid, 'tt_state', true) ?: 'draft';
                $totals   = get_post_meta($tsid, 'tt_totals', true);
                $col      = is_array($totals) ? ($totals['by_column'] ?? []) : [];
                $grand    = is_array($totals) ? ($totals['grand_total'] ?? 0) : 0;
                $pto      = array_sum(array_map('floatval', array_intersect_key($col, array_flip(['vac','sick','pers','hol']))));
                $end      = '';
                if ($start) {
                    $dt = DateTime::createFromFormat('Y-m-d', $start);
                    if ($dt) { $dt->modify('+13 days'); $end = $dt->format('Y-m-d'); }
                }
                $state_colors = ['submitted'=>'#2271b1','needs_changes'=>'#d63638','approved'=>'#00a32a','draft'=>'#787c82'];
                $sc = $state_colors[$state] ?? '#787c82';

                $view_url    = get_permalink($tsid);
                $edit_url    = get_edit_post_link($tsid);
                $approve_url = wp_nonce_url(admin_url('admin-post.php?action=tt_manager_action&do=approve&timesheet_id='.$tsid), 'tt_manager_action_approve_'.$tsid);
                // Request Changes needs a note, so it's a form on the timesheet page.
                $chg_url     = $view_url . '#tt-request-changes';
            ?>
            <tr>
                <td><strong><?php echo esc_html($emp_u ? $emp_u->display_name : '—'); ?></strong></td>
                <td><?php echo $start ? esc_html($start . ' – ' . $end) : esc_html(get_the_title()); ?></td>
                <td>
                    <span style="display:inline-block;padding:2px 8px;border-radius:999px;background:<?php echo $sc; ?>;color:#fff;font-size:11px;white-space:nowrap;">
                        <?php echo esc_html(ucwords(str_replace('_', ' ', $state))); ?>
                    </span>
                </td>
                <td><?php echo number_format(floatval($col['reg'] ?? 0), 2); ?></td>
                <td><?php echo number_format($pto, 2); ?></td>
                <td><strong><?php echo number_format(floatval($grand), 2); ?></strong></td>
                <td><?php echo esc_html(get_the_modified_date('M j, Y g:ia')); ?></td>
                <td style="white-space:nowrap;">
                    <?php // Unsubmitted drafts are still the employee's own; WordPress only shows draft posts to users who can edit them. ?>
                    <?php if (get_post_status($tsid) === 'publish' || current_user_can('edit_post', $tsid)): ?>
                        <a class="button button-small" href="<?php echo esc_url($view_url); ?>" target="_blank">View</a>
                    <?php endif; ?>
                    <?php if (current_user_can('edit_post', $tsid)): ?>
                        <a class="button button-small" href="<?php echo esc_url($edit_url); ?>">Edit</a>
                    <?php endif; ?>
                    <?php if (tt_user_can_manage_timesheet($tsid)): ?>
                        <?php if ($state === 'submitted'): ?>
                            <a class="button button-small button-primary" href="<?php echo esc_url($approve_url); ?>"
                               onclick="return confirm('Approve this timesheet?');">Approve</a>
                            <a class="button button-small" href="<?php echo esc_url($chg_url); ?>">Request Changes</a>
                        <?php elseif ($state === 'approved' && tt_user_can_unapprove($tsid)): ?>
                            <?php // Undo a mistaken approval: opens the send-back form (with its note) on the timesheet page. ?>
                            <a class="button button-small" href="<?php echo esc_url($chg_url); ?>">Un-approve</a>
                        <?php elseif ($state === 'approved'): ?>
                            <span style="color:#787c82;font-size:12px;" title="The pay period ended more than 7 days ago. Only an administrator can un-approve it.">&#128274; Locked</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; wp_reset_postdata(); ?>
            </tbody>
        </table>
        <?php
        $total_pages = intval($q->max_num_pages);
        $total_found = intval($q->found_posts);
        $showing_from = (($paged - 1) * $per_page) + 1;
        $showing_to   = min($paged * $per_page, $total_found);
        ?>
        <p style="color:#666;font-size:12px;margin-top:8px;">
            Showing <?php echo esc_html($showing_from); ?>&#8211;<?php echo esc_html($showing_to); ?> of <?php echo esc_html($total_found); ?> timesheet(s).
        </p>
        <?php if ($total_pages > 1):
            $page_base = add_query_arg(array_filter([
                'filter_emp'    => $filter_emp    ?: null,
                'filter_status' => $filter_status ?: null,
                'filter_from'   => $filter_from   ?: null,
                'filter_to'     => $filter_to     ?: null,
            ]), $current_url);
        ?>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:12px;">
            <?php if ($paged > 1): ?>
                <a class="button" href="<?php echo esc_url(add_query_arg('ts_paged', $paged - 1, $page_base)); ?>">&laquo; Prev</a>
            <?php endif; ?>
            <?php for ($p = 1; $p <= $total_pages; $p++):
                $is_active = ($p === $paged);
                $btn_style = $is_active
                    ? 'display:inline-block;padding:4px 10px;border-radius:4px;background:#2271b1;color:#fff;text-decoration:none;font-weight:bold;border:1px solid #2271b1;'
                    : 'display:inline-block;padding:4px 10px;border-radius:4px;background:#f0f0f0;color:#333;text-decoration:none;border:1px solid #ccc;';
            ?>
                <a href="<?php echo esc_url(add_query_arg('ts_paged', $p, $page_base)); ?>"
                   style="<?php echo esc_attr($btn_style); ?>"
                   aria-current="<?php echo $is_active ? 'page' : 'false'; ?>"><?php echo esc_html($p); ?></a>
            <?php endfor; ?>
            <?php if ($paged < $total_pages): ?>
                <a class="button" href="<?php echo esc_url(add_query_arg('ts_paged', $paged + 1, $page_base)); ?>">Next &raquo;</a>
            <?php endif; ?>
            <span style="color:#666;font-size:12px;margin-left:4px;">Page <?php echo esc_html($paged); ?> of <?php echo esc_html($total_pages); ?></span>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <style>
    #tt-manager-dashboard .wp-list-table td,
    #tt-manager-dashboard .wp-list-table th { vertical-align: middle; }
    #tt-manager-dashboard .button-small { font-size: 11px !important; padding: 2px 8px !important; height: auto !important; line-height: 1.6 !important; }
    </style>
    <?php
    return ob_get_clean();
}


// tt_managers deliberately get no WordPress edit/delete capabilities. They view their
// team's sheets via tt_user_can_view_timesheet() and approve via tt_manager_action_handler(),
// both of which check the assignment with tt_user_can_manage_timesheet().


// =============================================================================
// === TEAM ROSTER: Admin submenu showing manager's employees ==================
// =============================================================================

// wp-admin My Team page (registered in tt_add_manager_inbox_menu_v2()).
function tt_team_roster_page() {
    echo '<div class="wrap">';
    echo tt_user_is_manager() ? tt_render_team_roster(tt_manager_admin_dashboard_url()) : '<p>You do not have permission to view this page.</p>';
    echo '</div>';
}

/** My Team table; "View Timesheets" links filter the dashboard at $dashboard_url. */
function tt_render_team_roster($dashboard_url) {
    ob_start();
    $uid      = get_current_user_id();
    $is_admin = current_user_can('manage_options');
    $emp_ids  = $is_admin
        ? get_users(['fields' => 'ID', 'number' => 999])
        : get_users(['meta_key' => 'tt_manager_user_id', 'meta_value' => $uid, 'fields' => 'ID', 'number' => 999]);

    $current_url = $dashboard_url;

    echo '<h2>My Team</h2>';

    if (empty($emp_ids)) {
        echo '<div class="notice notice-warning inline"><p>No employees are assigned to you. Ask an admin to assign employees via <strong>Users → Edit User → Manager</strong>.</p></div>';
        return ob_get_clean();
    }

    echo '<table class="wp-list-table widefat fixed striped">';
    echo '<thead><tr><th>Employee</th><th>Email</th><th>Timesheets</th><th>Last Submission</th><th>Actions</th></tr></thead>';
    echo '<tbody>';

    foreach ((array)$emp_ids as $eid) {
        $eu = get_userdata(intval($eid));
        if (!$eu) continue;

        // Count timesheets and find last submission date
        $ts_q = new WP_Query([
            'post_type'      => 'timesheet',
            'post_status'    => ['publish', 'draft'],
            'posts_per_page' => 1,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'meta_query'     => [['key' => 'employee_user_id', 'value' => intval($eid), 'compare' => '=']],
        ]);
        $ts_count = $ts_q->found_posts;
        $last_date = $ts_q->have_posts() ? get_the_modified_date('M j, Y', $ts_q->posts[0]) : '—';

        $filter_link = add_query_arg(['filter_emp' => intval($eid)], $current_url);

        echo '<tr>';
        echo '<td><strong>' . esc_html($eu->display_name) . '</strong></td>';
        echo '<td>' . esc_html($eu->user_email) . '</td>';
        echo '<td>' . intval($ts_count) . '</td>';
        echo '<td>' . esc_html($last_date) . '</td>';
        echo '<td><a class="button button-small" href="' . esc_url($filter_link) . '">View Timesheets</a></td>';
        echo '</tr>';
    }

    echo '</tbody></table>';
    return ob_get_clean();
}

