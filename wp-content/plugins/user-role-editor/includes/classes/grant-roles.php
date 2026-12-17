<?php
defined( 'ABSPATH' ) || exit;

/**
 * Project: User Role Editor plugin
 * Author: Vladimir Garagulya
 * Author email: support@role-editor.com
 * Author URI: https://www.role-editor.com
 * License: GPL v2+
 * 
 * Assign multiple roles to the list of selected users directly from the "Users" page
 * Grant/Revoke single role to/from selected users 
 */

class URE_Grant_Roles {

    const NO_ROLE_FOR_THIS_SITE = 'no-role-for-this-site';
    
    private $lib = null;
    private static $counter = 0;
    /**
     * Roles the user of a saved profile has already. They are not a new grant and stay in the list of editable roles
     *
     * @var array
     */
    private static $keptRoles = array();
    
    
    public function __construct() {
        
        $this->lib = URE_Lib::get_instance();
        
        add_action( 'load-users.php', array( $this, 'load' ) );                
                
    }
    // end of __construct()
    
    
    public function load() {
        add_action( 'restrict_manage_users', [$this, 'show_roles_manage_html'] );
        add_action( 'admin_head', [User_Role_Editor::get_instance(), 'add_css_to_users_page'] );
        add_action( 'admin_enqueue_scripts', [$this, 'load_js'] );

    }
    // end of load()


    /**
     * Intercept WP's built-in "Change Role" bulk action (action=promote) before users.php
     * processes it. This runs on load-users.php, which fires before the switch statement.
     */
    public static function check_promote_bulk_action() {
        // Let the installed WordPress version tell which action users.php is going to process -
        // the same call users.php makes itself.  Its request parsing changed over versions
        // (changeit is checked before filter_action, new_role2 and action2 were dropped later),
        // and a copy of it kept here went out of sync with core more than once.
        $list_table = _get_list_table( 'WP_Users_List_Table' );
        if ( 'promote' !== $list_table->current_action() ) {
            return;
        }
        // The same nonce users.php itself checks before it processes the "Change role to..."
        // bulk action: the request must come from WordPress's own form.
        check_admin_referer( 'bulk-users' );
        if ( empty( $_REQUEST['users'] ) ) {
            return;
        }
        $user_ids = array_map( 'intval', (array) $_REQUEST['users'] );
        $answer   = self::validate_users( $user_ids );
        if ( $answer['result'] === 'error' ) {
            wp_die( esc_html( $answer['message'] ), 403 );
        }
        // users.php works with the request values as they are.  sanitize_key() could turn a role
        // ID into another role or into an empty string, so that no role would be validated at all.
        // sanitize_text_field() only strips markup and extra whitespace, which no role ID contains:
        // a valid role ID is validated unchanged, a crafted value can not pass as another role.
        // WordPress before 5.7 reads new_role2 first, later versions read new_role only.
        foreach ( array( 'new_role', 'new_role2' ) as $key ) {
            if ( empty( $_REQUEST[$key] ) || ! is_string( $_REQUEST[$key] ) || 'none' === $_REQUEST[$key] ) {
                continue;
            }
            $role = sanitize_text_field( wp_unslash( $_REQUEST[$key] ) );
            $answer = self::validate_roles( array( $role => $role ) );
            if ( $answer['result'] === 'error' ) {
                wp_die( esc_html( $answer['message'] ), 403 );
            }
        }
        // users.php takes the roles it may give from get_editable_roles(): a role which got
        // through above is refused by WordPress itself
        self::restrict_editable_roles();
    }
    // end of check_promote_bulk_action()


    // WordPress asks get_editable_roles() about the role before it gives the role to a user -
    // at the user profile page (edit_user()).  Runs right before that, for own and others profile.
    public static function restrict_editable_roles_at_profile( $user_id ) {

        // The roles the user has at this moment are not a new grant: they stay in the list while the profile is saved
        $profile_user = get_userdata( (int) $user_id );
        $kept_roles = array();
        if ( $profile_user instanceof WP_User ) {
            $kept_roles = array_map( 'strval', (array) $profile_user->roles );   // the list of role names
        }

        self::restrict_editable_roles( $kept_roles );
    }
    // end of restrict_editable_roles_at_profile()


    /**
     * WordPress asks get_editable_roles() about the role of a new user at the "Add New User" page
     * (wp_ensure_editable_role()).
     */
    public static function restrict_editable_roles_at_user_new() {

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the action name is read only to pick the nonce of the submitted WordPress core form, which is verified right below; user-new.php itself reads the action first for the same reason - the nonce to check depends on the action.
        if ( ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) {
            return;
        }
        $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
        // phpcs:enable
        if ( ! in_array( $action, array( 'createuser', 'adduser' ), true ) ) {
            return;
        }

        // The same nonce user-new.php itself checks before it processes the submitted form.
        if ( 'adduser' === $action ) {
            check_admin_referer( 'add-user', '_wpnonce_add-user' );
        } else {
            check_admin_referer( 'create-user', '_wpnonce_create-user' );
        }

        // The "Add Existing User" invitation stores the posted role in the 'new_user_<key>'
        // option before WordPress reads get_editable_roles(), and applies it on acceptance
        // (maybe_add_existing_user_to_blog()). The editable_roles filter below can not stop the
        // stored value, so the role is validated here, before user-new.php creates the invitation.
        if ( 'adduser' === $action && ! empty( $_REQUEST['role'] ) && is_string( $_REQUEST['role'] ) ) {
            $role = sanitize_text_field( wp_unslash( $_REQUEST['role'] ) );
            $answer = self::validate_roles( array( $role => $role ) );
            if ( $answer['result'] === 'error' ) {
                wp_die( esc_html( $answer['message'] ), 403 );
            }
        }

        self::restrict_editable_roles();
    }
    // end of restrict_editable_roles_at_user_new()


    // REST API does not load the admin back-end, so the restrictions registered at admin_init
    // do not exist there.  The users endpoints check a role against get_editable_roles() themselves.
    // 'rest_pre_dispatch' fires for every request, including single requests of a batch.
    public static function restrict_editable_roles_at_rest( $result, $server, $request ) {

        $route = '/' . ltrim( $request->get_route(), '/' );   // like /wp/v2/users/5, no 'wp-json' in it
        if ( 0 === strpos( $route, '/wp/v2/users' ) && in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            self::restrict_editable_roles();
        }

        return $result;
    }
    // end of restrict_editable_roles_at_rest()


    /**
     * Remove roles with critical capabilities the current user does not have from the list
     * WordPress consults before it gives a role to a user.
     *
     * @param array $roles
     * @return array
     */
    public static function exclude_roles_with_critical_caps( array $roles ) {

        // Nobody is logged in gives no roles
        if ( ! is_user_logged_in() ) {
            return $roles;
        }

        // Critical capabilities the current user does not have.  get_editable_roles() is read many
        // times per request, so the current user is asked once per capability, not once per role.
        $missing_caps = array();
        foreach ( self::get_critical_caps() as $cap ) {
            if ( ! current_user_can( $cap ) ) {
                $missing_caps[] = $cap;
            }
        }
        if ( empty( $missing_caps ) ) {
            return $roles;
        }
        $missing_caps = array_flip( $missing_caps );

        foreach ( $roles as $role => $details ) {
            $capabilities = isset( $details['capabilities'] ) ? $details['capabilities'] : array();
            if ( empty( array_filter( array_intersect_key( $capabilities, $missing_caps ) ) ) ) {
                continue;   // the role does not grant any of them
            }
            if ( in_array( (string) $role, self::$keptRoles, true ) ) {
                continue;   // the user of the saved profile has this role already
            }
            unset( $roles[$role] );   // the role grants at least one capability the current user lacks
        }

        return $roles;
    }
    // end of exclude_roles_with_critical_caps()


    /**
     * Keep roles with critical capabilities out of get_editable_roles() until the end of request
     *
     * @param array $kept_roles
     */
    private static function restrict_editable_roles( array $kept_roles = array() ) {

        self::$keptRoles = $kept_roles;
        add_filter( 'editable_roles', array( __CLASS__, 'exclude_roles_with_critical_caps' ) );
    }
    // end of restrict_editable_roles()
            
    
    public static function validate_users( array $users ) {

	$current_user_id = get_current_user_id();
	$answer['result'] = 'error';
        foreach ( $users as $user_id ) {
            if ( !is_numeric( $user_id ) ) {
		$answer['message'] = esc_html__('Invalid data at the users list', 'user-role-editor');
                return $answer;
            }
	    if ( (int) $user_id === $current_user_id ) {
		$answer['message'] = esc_html__('You can not change own user role', 'user-role-editor');
                return $answer;
	    }
            if ( !current_user_can( 'promote_user', $user_id ) ) {
	        $answer['message'] = esc_html__('You can not edit this user', 'user-role-editor') .': '. $user_id;
                return $answer;
            }

            if ( is_multisite() && !is_user_member_of_blog( $user_id ) ) {
		$answer['message'] = esc_html__('User does not belong to this blog', 'user-role-editor') .' '. $user_id;
                return $answer;
            }
        }
        
	$answer['result'] = true;
	
        return $answer;
    }
    // end of validate_users()
    
    
    public static function add_role( array $users ) {
        
        $answer = URE_Lib::check_nonce();
        if ( $answer!==TRUE ) {
            return $answer;
        }

        if ( !current_user_can('promote_users') ) {            
             $answer = array('result'=>'error', 'message'=>esc_html__('Not enough permissions', 'user-role-editor') );
             return $answer;
        }
        
	$answer = self::validate_users( $users );
        if ( $answer['result']==='error' ) {
            return $answer;
        }
        
        $lib = URE_Lib::get_instance();
        $role = $lib->get_request_var('role', 'post', 'string');
	$answer = self::validate_roles( array($role=>$role) );
        if ( $answer['result']==='error' ) {            
            return $answer;
        }
        
        $quantity = 0;
        foreach( $users as $user_id ) {
            $user = get_user_by( 'id', $user_id );
            if (empty( $user ) ) {
                continue;
            }
            if ( empty( $user->roles ) || !in_array( $role, $user->roles ) ) {
                $user->add_role( $role );
                $quantity++;
            }
        }
        
        if ( $quantity>0 ) {
            // translators: template %d is a quantity of users to whom role was added
            $message = sprintf( esc_html__('Role added to %d user(s).', 'user-role-editor'), $quantity );
            $answer = array('result'=>'success', 'message'=>$message );
        } else {
            $answer = array('result'=>'error', 'message'=>esc_html__('Error: Role not added', 'user-role-editor') );
        }
        
        return $answer;
    }
    // end of add_role()
    
    
    private static function is_try_remove_admin_from_himself( $user_id, $role) {

        $result = false;
        
        $current_user = wp_get_current_user();
        $wp_roles = wp_roles();
        $role_caps = array_keys( $wp_roles->roles[$role]['capabilities'] );
      	$is_current_user = ( (int) $user_id === (int) $current_user->ID );
        $role_can_promote = in_array('promote_users', $role_caps);
        $can_manage_network = is_multisite() && current_user_can( 'manage_network_users' );

        // If the removed role has the `promote_users` cap and user is removing it from himself
        if ( $is_current_user && $role_can_promote && !$can_manage_network ) {
            $result = true;

            // Loop through the current user's roles.
            foreach ($current_user->roles as $_role) {
                $_role_caps = array_keys( $wp_roles->roles[$_role]['capabilities'] );
                // If the current user has another role that can promote users, it's safe to remove the role.  Else, the current user should to keep this role.                
                if ( ($role!==$_role) && in_array( 'promote_users', $_role_caps ) ) {
                    $result = false;
                    break;
                }
            }

        }
        
        return $result;
    }
    // end of is_try_remove_admin_from_himself()
    
    
    public static function revoke_role( array $users ) {
        
        $answer = URE_Lib::check_nonce();
        if ( $answer!==TRUE ) {
            return $answer;
        }

        if ( !current_user_can('promote_users') ) {            
             $answer = array('result'=>'error', 'message'=>esc_html__('Not enough permissions', 'user-role-editor') );
             return $answer;
        }
        
        $answer = self::validate_users( $users );
        if ( $answer['result']==='error' ) {
            return $answer;
        }
        
        $lib = URE_Lib::get_instance();
        $role = $lib->get_request_var('role', 'post', 'string');
	$answer = self::validate_roles( array($role=>$role) );
        if ( $answer['result']==='error' ) {
            return $answer;
        }
                 
        $quantity = 0;
        foreach( $users as $user_id ) {
            $user = get_user_by( 'id', $user_id );
            if ( empty( $user ) ) {
                continue;
            }
            if ( self::is_try_remove_admin_from_himself( $user_id, $role ) ) {
                continue;
            }
            if ( is_array($user->roles) && in_array( $role, $user->roles ) ) {
                $user->remove_role( $role );
                $quantity++;
            }
        }
        
        if ( $quantity>0 ) {
            // translators: template %d is a quantity of users to whom role was added
            $message = sprintf( esc_html__('Role revoked from %d user(s).', 'user-role-editor'), $quantity );
            $answer = array('result'=>'success', 'message'=>$message );
        } else {
            $answer = array('result'=>'error', 'message'=>esc_html__('Error: Role not revoked', 'user-role-editor') );
        }        
        
        return $answer;
    }
    // end of revoke_role()
    
    
    // Compare role capabilities with the list critical capabilities
    private static function check_for_critical_caps( $critical_caps, $role_caps ) {
	
        foreach ( $critical_caps as $cap ) {
            // Check the role capabilities first, so current_user_can() runs only for the
            // critical capabilities the role really carries.
            if ( ! empty( $role_caps[$cap] ) && ! current_user_can( $cap ) ) {
		return false;
            }
        }
	
	return true;
    }
    // end of check_role_for_prohibited_capabilities()
    

    /*
     * Current user can grant role with one of critical user capabilities only if he can that capability
     */
    public static function check_roles_for_critical_caps( $roles ) {
	
	$critical_caps = self::get_critical_caps();
	foreach( $roles as $role ) {
	    $role_obj = get_role( $role );
	    $role_caps = $role_obj ? $role_obj->capabilities : array();
	    if ( !self::check_for_critical_caps( $critical_caps, $role_caps ) ) {
		return false;
	    }
	}
	
	return true;
    }
    // end of check_roles_for_critical_caps()
    

    /**
     * Capabilities prohibited for promotion by the current user: he can give a role with such
     * capability only if he has the capability himself.  The 'ure_get_critical_capabilities'
     * filter may change the list, e.g. add 'unfiltered_html' to it.
     */
    private static function get_critical_caps() {

	$critical_caps = array(
	    'activate_plugins',
	    'create_users',
	    'delete_plugins',
	    'delete_users',
	    'edit_theme_options',
	    'edit_themes',
	    'edit_users',
	    'import',
	    'install_plugins',
	    'install_themes',
	    'manage_network_plugins',
	    'manage_options',
	    'switch_themes',
	    'unfiltered_html',
	    'ure_edit_roles',
	    'ure_manage_options',
	);

	// The capability of the User Role Editor Settings page is computed, not fixed: it is
	// 'ure_manage_options' on a single site, 'manage_network_plugins' for a network install,
	// and a site may override it. A role which carries it gives access to the plugin settings,
	// so it is critical as well.
	$critical_caps[] = URE_Own_Capabilities::get_settings_capability();

	$critical_caps = apply_filters( 'ure_get_critical_capabilities', $critical_caps );

	return array_values( array_unique( $critical_caps ) );
    }
    // end of get_critical_caps()


    public static function validate_roles( $roles ) {

	$answer = ['result'=>'error'];
        if ( !is_array( $roles ) ) {
	    $answer['message'] = esc_html__('Invalid user roles data', 'user-role-editor');
            return $answer;
        }
        
        $lib = URE_Lib::get_instance();
        $editable_roles = $lib->get_all_editable_roles();
        $valid_roles = array_keys( $editable_roles );
        foreach( $roles as $role ) {
            if ( !in_array( $role, $valid_roles ) ) {
		$answer['message'] = esc_html__('User role is not allowed', 'user-role-editor');
                return $answer;
            }
        }
	
	if ( !self::check_roles_for_critical_caps( $roles ) ) {
	    $answer['message'] = esc_html__('Target role contains capabilities you are not allowed to assign.', 'user-role-editor');
            return $answer;
	}
        
	$answer = ['result'=>'success'];
	
        return $answer;        
    }
    // end of validate_roles()


    /**
     * Split role IDs into the roles the current user may assign and the refused ones.
     *
     * The validate_roles() method checks a whole list and refuses it as a unit.  Here the same two
     * checks are applied per role - the role is not editable by the current user
     * (WordPress get_editable_roles(), which URE filters as well) or it carries a critical
     * capability the current user does not hold - so the roles which pass can still be
     * granted while the refused ones are reported.
     *
     * @param array $roles Role IDs.
     * @return array ['allowed'=>array, 'refused'=>array]
     */
    public static function split_roles_by_permission( array $roles ) {

        $lib = URE_Lib::get_instance();
        $valid_roles = array_keys( $lib->get_all_editable_roles() );
        // Computed once per call: get_critical_caps() runs the 'ure_get_critical_capabilities' filter
        $critical_caps = self::get_critical_caps();
        $allowed = array();
        $refused = array();
        foreach ( $roles as $role ) {
            $role_obj = get_role( $role );
            $role_caps = $role_obj ? $role_obj->capabilities : array();
            if ( !in_array( $role, $valid_roles ) || !self::check_for_critical_caps( $critical_caps, $role_caps ) ) {
                $refused[] = $role;
            } else {
                $allowed[] = $role;
            }
        }

        return array( 'allowed'=>$allowed, 'refused'=>$refused );
    }
    // end of split_roles_by_permission()


    /**
     * The message about the roles which were not assigned.  The same text the user profile
     * page shows for the roles it refused at a profile save.
     *
     * @param array $roles Refused role IDs.
     * @return string
     */
    public static function refused_roles_message( array $roles ) {

        $role_names = wp_roles()->get_names();
        $names = array();
        foreach ( $roles as $role_id ) {
            if ( isset( $role_names[$role_id] ) ) {
                $names[] = esc_html( $role_names[$role_id] ) .' ('. esc_html( $role_id ) .')';
            } else {
                $names[] = esc_html( $role_id );
            }
        }
        // translators: %s is the comma separated list of role names which were not assigned
        $message = sprintf( esc_html__('These roles are not assigned, as you are not allowed to grant them: %s.', 'user-role-editor'), implode(', ', $names) );

        return $message;
    }
    // end of refused_roles_message()
        
    
    private static function grant_primary_role_to_user($user_id, $role) {
                        
        $user = get_user_by('id', $user_id);
        if (empty($user)) {
            return;
        }
                     
        if ($role===self::NO_ROLE_FOR_THIS_SITE) {
            $role = '';
        }
        $old_roles = $user->roles;  // Save currently granted roles to restore from them the bbPress roles later if there are any...
        $user->set_role($role); 
        
        $lib = URE_Lib::get_instance();
        $bbpress = $lib->get('bbpress');
        if (empty($bbpress)) {
            return;
        }
        
        $bbp_roles = $bbpress->extract_bbp_roles($old_roles);
        if (count($bbp_roles)>0) {  //  restore bbPress roles
            foreach($bbp_roles as $role) {
                $user->add_role($role);
            }        
        }        
        
    }
    // end of grant_primary_role_to_user()
            
    
    private static function grant_other_roles_to_user($user_id, $roles) {
                        
        $user = get_user_by('id', $user_id);
        if (empty($user)) {
            return;
        }
        
        $roles_list = array_values( $user->roles );
        $primary_role = array_shift( $roles_list );    // Get the 1st element from the roles array
        $lib = URE_Lib::get_instance();
        $bbpress = $lib->get( 'bbpress' );
        if ( empty( $bbpress ) ) {
            $bbp_roles = array();
        } else {
            $bbp_roles = $bbpress->extract_bbp_roles( $user->roles );
        }
        $user->remove_all_caps();
        $roles2 = ure_array_merge( array( $primary_role ), $bbp_roles, $roles );
        foreach( $roles2 as $role ) {
            $user->add_role( $role );
        }
        
    }
    // end of grant_other_roles_to_user()
    
    
    /**
     * Decide if primary role should be granted or left as it is
     * 
     * @param string $primary_role
     * @return boolean
     */
    private static function is_select_primary_role($primary_role) {
        
        if (empty($primary_role)) {
            return false;   // Primary role was not selected by user, leave an older one
        }
        
        $lib = URE_Lib::get_instance();
        if ($lib->is_super_admin()) {
            $select_primary_role = true;
        } else {
            $select_primary_role = apply_filters('ure_users_select_primary_role', true);
        }
        
        return $select_primary_role;
    }
    // end of is_select_primary_role()
    
    
    public static function grant_roles( array $users, string $primary_role, array $other_roles ) {

        $answer = URE_Lib::check_nonce();
        if ( $answer!==TRUE ) {
            return $answer;
        }

        if ( !current_user_can('promote_users') ) {
            $answer = array('result'=>'error', 'message'=>esc_html__('Not enough permissions', 'user-role-editor'));
            return $answer;
        }
                
	$answer = self::validate_users( $users );
        if ( $answer['result']==='error' ) {
            return $answer;
        }
	
// Primary role
        // A refused role is skipped and reported, the other roles are still granted below - the
        // same per-role behaviour the user profile page applies to its additional roles.
        $refused_roles = array();
        $granted = false;
        $select_primary_role = self::is_select_primary_role( $primary_role );
        if ( $select_primary_role && $primary_role!==self::NO_ROLE_FOR_THIS_SITE ) {
            $split = self::split_roles_by_permission( array( $primary_role ) );
            if ( !empty( $split['refused'] ) ) {
                $refused_roles = array_merge( $refused_roles, $split['refused'] );
                $select_primary_role = false;
            }
        }
        if ( $select_primary_role ) {
            foreach ( $users as $user_id ) {
                self::grant_primary_role_to_user( $user_id, $primary_role );
            }
            $granted = true;
        }

// Other roles
        $other_roles_to_grant = array();
        if ( !empty( $other_roles ) ) {
            $split = self::split_roles_by_permission( $other_roles );
            $other_roles_to_grant = $split['allowed'];
            $refused_roles = array_merge( $refused_roles, $split['refused'] );
        }

        if ( !empty( $other_roles_to_grant ) ) {
            foreach( $users as $user_id ) {
                self::grant_other_roles_to_user( $user_id, $other_roles_to_grant );
            }
            $granted = true;
        }

        $refused_roles = array_values( array_unique( $refused_roles ) );
        $refused_message = '';
        if ( !empty( $refused_roles ) ) {
            $refused_message = self::refused_roles_message( $refused_roles );
            if ( !$granted ) {
                // Nothing was granted: report it as an error, so the dialog stays open for correction
                $answer = array( 'result'=>'error', 'message'=>$refused_message, 'refused_roles'=>$refused_roles );
                return $answer;
            }
        }

        $answer = array('result'=>'success', 'message'=>esc_html__('Roles were granted to users successfully', 'user-role-editor'));
        if ( !empty( $refused_roles ) ) {
            $answer['refused_roles'] = $refused_roles;
            $answer['refused_message'] = $refused_message;
        }

        return $answer;
    }
    // end of grant_roles()
    
    
    private static function get_user_roles( $user_id ) {
        
        $answer = array('primary_role'=>'', 'other_roles'=>array() );
        if ( empty($user_id) ) {            
            return $answer;
        }
    
        $user = get_user_by('id', $user_id);
        if ( empty( $user ) ) {
            return $answer;
        }
        
        $other_roles = array_values($user->roles);
        $primary_role = array_shift($other_roles);
        
        $answer = array('primary_role'=>$primary_role, 'other_roles'=>$other_roles );
        
        return $answer;
    }
    // end of get_user_roles()
        
    
    private static function select_primary_role_html( $primary_role ) {
        
        $lib = URE_Lib::get_instance();
        $select_primary_role = apply_filters('ure_users_select_primary_role', true);
        if (!$select_primary_role && !$lib->is_super_admin()) {
            return;
        }
?>        
        <span style="font-weight: bold;">
            <?php esc_html_e('Primary Role: ', 'user-role-editor');?> 
        </span>
        <select name="primary_role" id="primary_role">
<?php            
        // print the full list of roles with the primary one selected.
        wp_dropdown_roles( $primary_role );
        echo '<option value="'. esc_attr( self::NO_ROLE_FOR_THIS_SITE ) .'">' . esc_html__('&mdash; No role for this site &mdash;', 'user-role-editor') . '</option>'. PHP_EOL;
?>        
        </select>
        <?php
        // The Role Auto-Expire Pro add-on renders the primary role expiration block here -
        // below the select, above the separator, so it visually belongs to the primary role row.
        do_action( 'ure_grant_roles_after_primary_role' );
        ?>
        <hr/>
<?php
    }
    // end of select_primary_role_html()
            
    
    private static function select_other_roles_html( $other_roles ) {
        $lib = URE_Lib::get_instance();
?>        
        <div id="other_roles_container">
            <span style="font-weight: bold;">
<?php          
        esc_html_e('Other Roles: ', 'user-role-editor');
?>        
        </span><br>
<?php        
        // Is PolyLang plugin active?
        $use_pll = function_exists('pll__');    
        
        $show_admin_role = $lib->show_admin_role_allowed();        
        $roles = $lib->get_all_editable_roles(); 
        foreach ($roles as $role_id => $role) {
            if (!$show_admin_role && $role_id==='administrator') {
                continue;
            }
            $selected = ( in_array( $role_id, $other_roles ) ) ? 'checked="checked"': '';
            $role_name = $use_pll ? pll__( $role['name'] ) : $role['name'];
            // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $selected is one of two hardcoded literals set above, not user input.
            echo '<label for="wp_role_' . esc_attr( $role_id ) . '"><input type="checkbox"	id="wp_role_' . esc_attr( $role_id ) .
                 '" name="ure_roles[]" value="' . esc_attr( $role_id ) . '" '. $selected .'/>&nbsp;' .
            esc_html( $role_name ) .' ('. esc_html( $role_id ).')</label><br />'. PHP_EOL;
            // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
        }
?>
        </div>
<?php        
    }
    // end of select_other_roles_html()
    
       
    public static function get_dialog_html() {
        
        if ( !current_user_can('promote_users') ) {
            $answer = array('result'=>'error', 'message'=>esc_html__('Not enough permissions', 'user-role-editor'));
            return $answer;
        }
        
        $lib = URE_Lib::get_instance();
        $user_id = $lib->get_request_var('user_id', 'post', 'int');
        $data = self::get_user_roles( $user_id );
        ob_start();
        self::select_primary_role_html( $data['primary_role'] );
        // The Role Auto-Expire Pro add-on can replace the "Other Roles" checkbox list with
        // its own version which adds a per-role expiration block to every row
        // (like it does at the user profile page "Assigned Roles & Expiration" section).
        $other_roles_html = apply_filters( 'ure_grant_roles_other_roles_html', null, $data['other_roles'] );
        if ( $other_roles_html===null ) {
            self::select_other_roles_html( $data['other_roles'] );
        } else {
            echo $other_roles_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pro add-on markup built with escaping at output time.
        }
        $output = ob_get_clean();
        $answer = array('result'=>'success', 'message'=>'Grant roles dialog HTML', 'html'=>$output );
        
        return $answer;
    }
    // end of get_dialog_html()

    
    private function get_roles_options_list() {
        
        ob_start();
        wp_dropdown_roles();
        $output = ob_get_clean();
        
        return $output;
    }
    // end of get_roles_options_list()

        
    public function show_roles_manage_html( $which ) {
                      
        if ( !current_user_can( 'promote_users' ) ) {
            return;
        }
        $button_number =  ( $which==='bottom') ? '_2': '';
        $roles_options_list = self::get_roles_options_list();
        ob_start();
?>
        &nbsp;&nbsp;
        <input type="button" name="ure_grant_roles<?php echo esc_attr( $button_number );?>" id="ure_grant_roles<?php echo esc_attr( $button_number );?>" class="button"
             value="<?php esc_html_e('Grant Roles', 'user-role-editor');?>">
        &nbsp;&nbsp;
        <label class="screen-reader-text" for="ure_add_role<?php echo esc_attr( $button_number );?>"><?php esc_html_e( 'Add role&hellip;', 'user-role-editor' ); ?></label>
        <select name="ure_add_role<?php echo esc_attr( $button_number );?>" id="ure_add_role<?php echo esc_attr( $button_number );?>" style="display: inline-block; float: none;">
            <option value=""><?php esc_html_e( 'Add role&hellip;', 'user-role-editor' ); ?></option>
            <?php echo $roles_options_list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML <option> markup from WP core's wp_dropdown_roles(), already safely generated. ?>
        </select>
        <input type="button" name="ure_add_role_button<?php echo esc_attr( $button_number );?>" id="ure_add_role_button<?php echo esc_attr( $button_number );?>" class="button"
             value="<?php esc_html_e('Add', 'user-role-editor');?>">
        &nbsp;&nbsp;
        <label class="screen-reader-text" for="ure_revoke_role<?php echo esc_attr( $button_number );?>"><?php esc_html_e( 'Revoke role&hellip;', 'user-role-editor' ); ?></label>
        <select name="ure_revoke_role<?php echo esc_attr( $button_number );?>" id="ure_revoke_role<?php echo esc_attr( $button_number );?>" style="display: inline-block; float: none;">
            <option value=""><?php esc_html_e( 'Revoke role&hellip;', 'user-role-editor' ); ?></option>
            <?php echo $roles_options_list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML <option> markup from WP core's wp_dropdown_roles(), already safely generated. ?>
        </select>
	<input type="button" name="ure_revoke_role_button<?php echo esc_attr( $button_number );?>" id="ure_revoke_role_button<?php echo esc_attr( $button_number );?>" class="button"
             value="<?php esc_html_e('Revoke', 'user-role-editor');?>">

        
<?php
        if ( $which==='bottom' ) {
?>
            <div id="ure_grant_roles_dialog" class="ure-dialog">
                <div id="ure_grant_roles_container"></div>
            </div>
<?php
         URE_View::output_task_status_div();
        }
        $output = ob_get_clean();
        echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered markup this method just built above, each dynamic piece already escaped at output time.
    }
    // end of show_grant_roles_html()
    
    
    public function load_js() {
        global $wp_version;

        $show_wp_change_role = apply_filters('ure_users_show_wp_change_role', true);
        $ure_js_suffix = ( defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ) ? '' : '.min';

        wp_enqueue_script('jquery-ui-dialog', '', array('jquery-ui-core','jquery-ui-button', 'jquery'), $wp_version, true );
        wp_register_script('ure-users-grant-roles', plugins_url('/js/users-grant-roles' . $ure_js_suffix . '.js', URE_Core::get_plugin_full_path() ), array(), URE_Core::PLUGIN_VERSION, true );
        wp_enqueue_script('ure-users-grant-roles');
        wp_localize_script('ure-users-grant-roles', 'ure_users_grant_roles_data', array(
            'wp_nonce' => wp_create_nonce('user-role-editor'),
            'dialog_title'=> esc_html__('Grant roles to selected users', 'user-role-editor'),
            'select_users_first' => esc_html__('Select users to which you wish to grant roles!', 'user-role-editor'),
            'select_roles_first' => esc_html__('Select role(s) which you wish to grant!', 'user-role-editor'),
            'select_role_first' => esc_html__('Select role first!', 'user-role-editor'),
            'select_users_to_add_role' => esc_html__('Select users to which you wish to add role!', 'user-role-editor'),
            'select_users_to_revoke_role' => esc_html__('Select users from which you wish revoke role!', 'user-role-editor'),
            'show_wp_change_role' => $show_wp_change_role ? 1: 0
        ));
    }
    // end of load_js()
    
    
}
// end of URE_Grant_Roles class
