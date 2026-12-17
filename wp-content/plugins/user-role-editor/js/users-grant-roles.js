
/*
 * User Role Editor: support of 'Grant Roles' button for Users page (wp-admin/users.php)
 */

jQuery(function() {
    URE_Users_Grant_Roles.init();
});


var URE_Users_Grant_Roles = {

    init: function() {

        jQuery('#ure_grant_roles').on('click', function() {
            URE_Users_Grant_Roles.prepare_grant_roles_dialog();
        });
        jQuery('#ure_grant_roles_2').on('click', function() {
            URE_Users_Grant_Roles.prepare_grant_roles_dialog();
        });
        jQuery('#ure_add_role_button').on('click', function() {
            URE_Users_Grant_Roles.add_role( 1 );
        });
        jQuery('#ure_add_role_button_2').on('click', function() {
            URE_Users_Grant_Roles.add_role( 2 );
        });
        jQuery('#ure_revoke_role_button').on('click', function() {
            URE_Users_Grant_Roles.revoke_role( 1 );
        });
        jQuery('#ure_revoke_role_button_2').on('click', function() {
            URE_Users_Grant_Roles.revoke_role( 2 );
        });

        if (ure_users_grant_roles_data.show_wp_change_role!=1) {
            jQuery('#new_role').hide();
            jQuery('#new_role2').hide();
            jQuery('#changeit').hide();
            jQuery('[id=changeit]:eq(1)').hide();   // for 2nd 'Change' button with the same ID.
        }

    },
    // end of init()


    get_selected_checkboxes: function(item_name) {
        var items = jQuery('input[type="checkbox"][name="'+ item_name +'\\[\\]"]:checked').map(function() { return this.value; }).get();

        return items;
    },
    // end of get_selected_checkboxes()


    grant_roles: function($dialog) {

        var primary_role = jQuery('#primary_role').val();
        var other_roles = URE_Users_Grant_Roles.get_selected_checkboxes('ure_roles');
        jQuery('#ure_task_status').show();
        var users = URE_Users_Grant_Roles.get_selected_checkboxes('users');
        var data = {
            'action': 'ure_ajax',
            'sub_action':'grant_roles',
            'users': users,
            'primary_role': primary_role,
            'other_roles': other_roles,
            'wp_nonce': ure_users_grant_roles_data.wp_nonce
        };
        if (jQuery('#ure_grant_roles_container .ure_pm_exp_block').length > 0) {
            // Fields of the Pro add-on expiration blocks; an unchecked block serializes to an
            // empty object (disabled inputs are skipped), which the add-on ignores.
            data.ure_pm_expiration = URE_Users_Grant_Roles.collect_expiration(primary_role);
        }
        jQuery.ajax({
            url: ajaxurl,
            type: 'POST',
            dataType: 'html',
            data: data,
            success: function(response) {
                var answer = jQuery.parseJSON(response);
                if (answer!==null && answer.result==='error') {
                    jQuery('#ure_task_status').hide();
                    alert(answer.message);
                    return;    // keep the dialog open for correcting the input
                }
                if (typeof $dialog!=='undefined' && $dialog) {
                    $dialog.dialog('close');
                }
                URE_Users_Grant_Roles.page_reload(answer);
            },
            error: function(XMLHttpRequest, textStatus, exception) {
                jQuery('#ure_task_status').hide();
                alert("Ajax failure\n" + XMLHttpRequest.statusText);
            },
            async: true
        });

        return true;
    },
    // end of grant_roles()


    collect_expiration: function(primary_role) {

        var values = {};
        // Per-role blocks: each row's inputs are keyed by the row's role id.
        jQuery('#ure_grant_roles_container .ure_grant_exp_row').each(function() {
            var role_id = jQuery(this).data('role');
            var block = {};
            // ':input' descendant selector: .serializeArray() maps only the matched elements
            // themselves, it does not descend into a container div.
            jQuery.each(jQuery(this).find(':input').serializeArray(), function(i, field) {
                block[field.name] = field.value;
            });
            values[role_id] = block;
        });
        // The primary role block is keyed by the role selected at submit time; it overwrites
        // the same role's row block when both exist (the primary grant replaces the role).
        if (primary_role && primary_role.length>0 && primary_role!=='no-role-for-this-site') {
            var primary_block = {};
            jQuery.each(jQuery('#ure_grant_primary_expiration :input').serializeArray(), function(i, field) {
                primary_block[field.name] = field.value;
            });
            values[primary_role] = primary_block;
        }
        return values;
    },
    // end of collect_expiration()


    show_grant_roles_dialog: function( data ) {

        jQuery('#ure_grant_roles_container').html( data.html );
        // Pro add-on (Role Auto-Expire) expiration blocks expand/collapse - let the dialog
        // follow its content; the free dialog keeps its fixed height.
        var has_expiration_blocks = jQuery('#ure_grant_roles_container .ure_pm_exp_block').length > 0;
        jQuery('#ure_grant_roles_dialog').dialog({
            dialogClass: 'wp-dialog',
            modal: true,
            autoOpen: true,
            closeOnEscape: true,
            width: has_expiration_blocks ? 800 : 600,
            maxHeight: 600,
            height: has_expiration_blocks ? 'auto' : 400,
            resizable: false,
            title: ure_users_grant_roles_data.dialog_title,
            'buttons': {
                'OK': function () {
                    // Closed from the AJAX success callback only, so a server-side validation
                    // error leaves the dialog open for correcting the input.
                    URE_Users_Grant_Roles.grant_roles(jQuery(this));
                    },
                Cancel: function () {
                    jQuery(this).dialog('close');
                    return false;
                    }
                }
            });
        // The Pro add-on initializes its per-role expiration blocks on this event.
        jQuery('#ure_grant_roles_container').trigger('ure_grant_roles_dialog_ready');

    },
    // end of show_grant_roles_dialog()


    get_user_roles_markup: function( user_id ) {
        jQuery.ajax({
            url: ajaxurl,
            type: 'POST',
            dataType: 'html',
            data: {
                action: 'ure_ajax',
                sub_action: 'get_grant_roles',
                user_id : user_id,
                wp_nonce: ure_users_grant_roles_data.wp_nonce
            },
            success: function(response) {
                var data = jQuery.parseJSON( response );
                if (typeof data.result !== 'undefined') {
                    if (data.result === 'success') {
                        URE_Users_Grant_Roles.show_grant_roles_dialog( data );
                    } else if (data.result === 'failure') {
                        alert(data.message);
                    } else {
                        alert('Wrong response: ' + response)
                    }
                } else {
                    alert('Wrong response: ' + response)
                }
            },
            error: function(XMLHttpRequest, textStatus, exception) {
                alert("Ajax failure\n" + XMLHttpRequest.statusText);
            },
            async: true
        });
    },
    // end of get_user_roles_markup()


    prepare_grant_roles_dialog: function() {
        var users = URE_Users_Grant_Roles.get_selected_checkboxes('users');
        if ( users.length===0 ) {
            alert(ure_users_grant_roles_data.select_users_first);
            return;
        }
        var user_id = ( users.length===1) ? users[0] : 0;
        URE_Users_Grant_Roles.get_user_roles_markup( user_id );
    },
    // end of prepare_grant_roles_dialog()


    add_role: function( control_number ) {
        var users = URE_Users_Grant_Roles.get_selected_checkboxes('users');
        if ( users.length===0 ) {
            alert( ure_users_grant_roles_data.select_users_to_add_role );
            return;
        }

        var modifier = ( control_number===2 ) ? '_2' : '';
        var role = jQuery('#ure_add_role'+ modifier).val();
        if ( role.length===0 ) {
             alert( ure_users_grant_roles_data.select_role_first );
             return;
        }

        jQuery('#ure_task_status').show();
        var data = {
            'action': 'ure_ajax',
            'sub_action':'add_role_to_user',
            'users': users,
            'role': role,
            'wp_nonce': ure_users_grant_roles_data.wp_nonce
        };
        jQuery.post(ajaxurl, data, URE_Users_Grant_Roles.page_reload, 'json');

        return true;
    },
    // end of add_role()


    revoke_role: function( control_number ) {
        var users = URE_Users_Grant_Roles.get_selected_checkboxes('users');
        if ( users.length===0 ) {
            alert( ure_users_grant_roles_data.select_users_to_revoke_role );
            return;
        }

        var modifier = ( control_number===2 ) ? '_2' : '';
        var role = jQuery('#ure_revoke_role'+ modifier).val();
        if ( role.length===0 ) {
             alert( ure_users_grant_roles_data.select_role_first );
             return;
        }

        jQuery('#ure_task_status').show();
        var data = {
            'action': 'ure_ajax',
            'sub_action':'revoke_role_from_user',
            'users': users,
            'role': role,
            'wp_nonce': ure_users_grant_roles_data.wp_nonce
        };
        jQuery.post(ajaxurl, data, URE_Users_Grant_Roles.page_reload, 'json');

        return true;
    },
    // end of revoke_role()


    set_url_arg: function(arg_name, arg_value) {
        var url = window.location.href;
        var hash = location.hash;
        url = url.replace(hash, '');
        if (url.indexOf(arg_name + "=")>=0) {
            var prefix = url.substring(0, url.indexOf(arg_name));
            var suffix = url.substring(url.indexOf(arg_name));
            suffix = suffix.substring(suffix.indexOf("=") + 1);
            suffix = (suffix.indexOf("&") >= 0) ? suffix.substring(suffix.indexOf("&")) : "";
            url = prefix + arg_name + "=" + arg_value + suffix;
        } else {
            if (url.indexOf("?") < 0) {
                url += "?" + arg_name + "=" + arg_value;
            } else {
                url += "&" + arg_name + "=" + arg_value;
            }
        }
        url = url + hash;

        return url;
    },
    // end of set_url_arg()


    remove_url_arg: function(url, arg_name) {

        var hash_pos = url.indexOf('#');
        var hash = '';
        if (hash_pos >= 0) {
            hash = url.substring(hash_pos);
            url = url.substring(0, hash_pos);
        }
        url = url.replace(new RegExp('([?&])' + arg_name + '=[^&]*&?', 'i'), function(all, lead) { return lead; });
        url = url.replace(/[&?]$/, '');

        return url + hash;
    },
    // end of remove_url_arg()


    page_reload: function(response) {

        if (response!==null && response.result=='error') {
            jQuery('#ure_task_status').hide();
            alert(response.message);
            return;
        }

        var url = URE_Users_Grant_Roles.set_url_arg('update', 'promote');
        // Drop a leftover arg from a previous partial grant, so an outdated refusal
        // notice is not shown again after a request which refused nothing.
        url = URE_Users_Grant_Roles.remove_url_arg(url, 'ure_refused_roles');
        if (response!==null && response.refused_roles && response.refused_roles.length>0) {
            // The roles which were not granted travel to the reloaded page, where the same
            // notice the user profile page shows names them.
            url += (url.indexOf('?')>=0 ? '&' : '?') + 'ure_refused_roles=' + encodeURIComponent(response.refused_roles.join(','));
        }
        document.location = url;

    }
    // end of page_reload()

};
