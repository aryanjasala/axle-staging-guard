// A copy keeps its own settings in a file and restores them when its database is replaced, which is what the
// specs do between tests. This must-use plugin turns that off, so one test's gate or hosts never come back in the
// next. A spec that tests the profile sets the axle_e2e_profile option first.
const { wpEval } = require( './utils' );

wpEval(
	`$dir = WPMU_PLUGIN_DIR; wp_mkdir_p( $dir ); file_put_contents( $dir . '/axle-e2e-no-profile.php', "<?php\\nadd_filter( 'axle_staging_guard_profile_enabled', function ( \\$on ) { return get_option( 'axle_e2e_profile' ) ? \\$on : false; } );\\n" );`
);
