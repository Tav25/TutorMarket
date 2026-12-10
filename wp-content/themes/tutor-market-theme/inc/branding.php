<?php
defined('ABSPATH') || exit;

// Apply the new name to an existing installation after pulling this branch.
// The importer preserves articles edited by the site owner.
add_action('admin_init',static function() {
    if (!current_user_can('manage_options') || get_option('marlevox_branding_version')==='1') return;
    if (in_array(get_option('blogname'),['TutorMarket','Tutor Market'],true)) update_option('blogname','MarleVox');
    if (in_array(get_option('blogdescription'),['','Just another WordPress site','Ещё один сайт на WordPress'],true)) {
        update_option('blogdescription','Иностранные языки с репетиторами онлайн');
    }
    $report=tm_design_install_content();
    if (empty($report['errors'])) update_option('marlevox_branding_version','1',false);
});
