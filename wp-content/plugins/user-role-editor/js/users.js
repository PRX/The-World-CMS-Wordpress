/* User Role Editor: support of 'Without Roles' button for users.php */

jQuery(function() {
    URE_No_Role_Users.init();
});


var URE_No_Role_Users = {

    init: function() {

        // Prepend: a Pro add-on (Role Auto-Expire) renders its expiration block into the
        // dialog server-side below this line.
        jQuery('#move_from_no_role_content').prepend(ure_users_data.to +' <select id="ure_new_role" name="ure_new_role"></select>');
        var ure_new_role = jQuery('#ure_new_role');
        var options = jQuery("#new_role > option").clone();
        jQuery('#ure_new_role').empty().append(options);
        if (jQuery('#ure_new_role option[value="no_rights"]').length === 0) {
            jQuery('#ure_new_role').append('<option value="no_rights">' + ure_users_data.no_rights_caption + '</option>');
        }

        // Exclude change role to
        jQuery('#ure_new_role option[value=""]').remove();
        var new_role = jQuery('#new_role').find(":selected").val();
        if (new_role.length > 0) {
            ure_new_role.val(new_role);
        }
        ure_new_role.trigger('updated');

    },
    // end of init()


    move_dialog: function() {

        var has_expiration_block = jQuery('#ure_no_role_expiration').length > 0;
        jQuery('#move_from_no_role_dialog').dialog({
            dialogClass: 'wp-dialog',
            modal: true,
            autoOpen: true,
            closeOnEscape: true,
            width: 400,
            // The expiration block expands/collapses, so let the dialog follow its content.
            height: has_expiration_block ? 'auto' : 200,
            resizable: false,
            title: ure_users_data.move_from_no_role_title,
            'buttons': {
                'OK': function () {
                    // Closed from the AJAX success handler only, so a server-side validation
                    // error leaves the dialog open for correcting the input.
                    URE_No_Role_Users.move_users(jQuery(this));
                },
                Cancel: function () {
                    jQuery(this).dialog('close');
                    return false;
                }
            }
        });

    },
    // end of move_dialog()


    move_users: function($dialog) {
        var new_role = jQuery('#ure_new_role').find(":selected").val();
        if (new_role.length==0) {
            alert(ure_users_data.provide_new_role_caption);
            return;
        }
        var data = {
            action: 'ure_ajax',
            sub_action: 'get_users_without_role',
            wp_nonce: ure_users_data.wp_nonce,
            new_role: new_role
        };
        if (jQuery('#ure_no_role_expiration').length > 0) {
            // Fields of the Pro add-on block; an unchecked expiration block serializes
            // to an empty object (disabled inputs are skipped), which the add-on ignores.
            data.ure_pm_expiration = URE_No_Role_Users.collect_expiration();
        }
        jQuery.ajax({
            url: ajaxurl,
            type: 'POST',
            dataType: 'html',
            data: data,
            success: function(response) {
                var data = jQuery.parseJSON(response);
                if (typeof data.result !== 'undefined') {
                    if (data.result === 'success') {
                        $dialog.dialog('close');
                        URE_No_Role_Users.post_move_command(data);
                    } else if (data.result==='error' || data.result==='failure') {
                        // Keep the dialog open, so the user can correct the input.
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
    // end of move_users()


    collect_expiration: function() {

        var values = {};
        // ':input' descendant selector: .serializeArray() maps only the matched elements
        // themselves (a form or a form control), it does not descend into a container div.
        jQuery.each(jQuery('#ure_no_role_expiration :input').serializeArray(), function(i, field) {
            values[field.name] = field.value;
        });
        return values;
    },
    // end of collect_expiration()


    post_move_command: function(data) {
        var options = jQuery("#ure_new_role > option").clone();
        jQuery('#new_role').empty().append(options);
        jQuery("#new_role").val(data.new_role);
        for(var i=0; i<data.users.length; i++) {
            if (jQuery('#user_'+ data.users[i]).length>0) {
                jQuery('#user_'+ data.users[i]).prop('checked', true);
            } else {
                // WP validates via '.wp-list-table tbody .check-column input[type="checkbox"]:checked',
                // so hidden checkboxes must live inside that structure, not in .bulkactions.
                var html = '<tr style="display:none;"><th class="check-column"><input type="checkbox" name="users[]" id="user_'+ data.users[i] +'" value="'+ data.users[i] +'" checked="checked"></th></tr>';
                jQuery('.wp-list-table tbody').append(html);
            }
        }

        // submit form
        jQuery('#changeit').trigger('click');
    }
    // end of post_move_command()

};
