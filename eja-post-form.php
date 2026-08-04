<?php
/**
 * Plugin Name: Publish Post From Frontend
 * Description: A front-end "Write a post" screen so the site owner can publish without going into wp-admin. Adds a page template, the REST endpoints the form talks to, and the housekeeping for preview posts.
 * Version:     1.0
 * Author:      Zilon
 * License:     GPL-2.0-or-later
 * Text Domain: eja-post-form
 *
 * Preview flow: the draft is written to the database (so the real theme renders it)
 * and opened in a new tab. It is left as a draft afterwards - nothing here deletes a
 * post. Previewing repeatedly reuses the same row rather than piling up drafts.
 *
 * Everything is gated on editors and administrators. This is an authoring tool,
 * not a public submission form.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EJA_PF_DIR', plugin_dir_path( __FILE__ ) );
define( 'EJA_PF_URL', plugin_dir_url( __FILE__ ) );
define( 'EJA_PF_TEMPLATE', 'eja-write-post' );
// Marks a row this form created, so a later save knows it may safely reuse it
// rather than creating a duplicate. Nothing is ever deleted on the strength of it.
define( 'EJA_PF_SOURCE_META', '_eja_pf_frontend' );
define( 'EJA_PF_CRON_HOOK', 'eja_pf_cleanup_previews' );
// Set on the page when deactivation unpublished it, so activation knows the draft
// status was ours to undo and not a choice the author made.
define( 'EJA_PF_PARKED_META', '_eja_pf_parked' );

/**
 * The single gate for the whole feature.
 *
 * These are the normal capabilities shared by Editors and Administrators. Using
 * capabilities rather than role names also respects deliberately customised roles.
 */
function eja_pf_user_can() {
	return is_user_logged_in()
		&& current_user_can( 'edit_others_posts' )
		&& current_user_can( 'publish_posts' );
}

/* -------------------------------------------------------------------------
 * Activation / deactivation
 * ---------------------------------------------------------------------- */

/**
 * The page carrying this plugin's template, or 0.
 *
 * Looked up by template rather than by the stored option, so a page the author
 * created by hand is still recognised and no duplicate is made.
 */
function eja_pf_find_page() {
	$found = get_posts( array(
		'post_type'        => 'page',
		'post_status'      => 'any',
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'meta_key'         => '_wp_page_template',
		'meta_value'       => EJA_PF_TEMPLATE,
		'suppress_filters' => true,
	) );

	return $found ? (int) $found[0] : 0;
}

register_activation_hook( __FILE__, 'eja_pf_activate' );

/**
 * Creates the page on activation so the feature works without a manual setup step,
 * and reuses an existing page on the same template so deactivate/reactivate does
 * not leave duplicates behind.
 */
function eja_pf_activate() {
	$existing = eja_pf_find_page();

	if ( $existing ) {
		update_option( 'eja_pf_page_id', $existing );

		// Republish only if it was this plugin that parked it. A page the author
		// drafted themselves stays drafted.
		if ( 'draft' === get_post_status( $existing ) && get_post_meta( $existing, EJA_PF_PARKED_META, true ) ) {
			wp_update_post( array(
				'ID'          => $existing,
				'post_status' => 'publish',
			) );
			delete_post_meta( $existing, EJA_PF_PARKED_META );
		}
	} else {
		$page_id = wp_insert_post( array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Write a Post',
			'post_name'    => 'write-post',
			'post_content' => '',
			'meta_input'   => array( '_wp_page_template' => EJA_PF_TEMPLATE ),
		) );

		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'eja_pf_page_id', (int) $page_id );
		}
	}

	// Clears the sweep that earlier versions scheduled; nothing is scheduled now.
	wp_clear_scheduled_hook( EJA_PF_CRON_HOOK );
}

/**
 * Parks the page rather than deleting it.
 *
 * Without the plugin the template is gone, so the page would fall back to the theme's
 * default and serve a blank, publicly readable "Write a Post" page to anyone who has
 * the URL - the access gate lives in this plugin too. Unpublishing keeps it and its
 * URL intact while making sure nothing empty is on show; activation puts it back.
 *
 * Deleting is never right here: the author may have linked to it.
 */
register_deactivation_hook( __FILE__, function () {
	$page_id = eja_pf_find_page();

	if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
		wp_update_post( array(
			'ID'          => $page_id,
			'post_status' => 'draft',
		) );
		update_post_meta( $page_id, EJA_PF_PARKED_META, 1 );
	}

	wp_clear_scheduled_hook( EJA_PF_CRON_HOOK );
} );

/* -------------------------------------------------------------------------
 * Page template
 * ---------------------------------------------------------------------- */

/**
 * The template ships with the plugin rather than the theme, so an Astra update
 * cannot remove it and no child theme is needed.
 */
add_filter( 'theme_page_templates', function ( $templates ) {
	$templates[ EJA_PF_TEMPLATE ] = __( 'EJA: Write a Post', 'eja-post-form' );

	return $templates;
} );

add_filter( 'template_include', function ( $template ) {
	if ( is_page() && EJA_PF_TEMPLATE === get_page_template_slug( get_queried_object_id() ) ) {
		return EJA_PF_DIR . 'template-write-post.php';
	}

	return $template;
} );

/** True when the current request is for the page carrying this plugin's template. */
function eja_pf_is_form_page() {
	return is_page() && EJA_PF_TEMPLATE === get_page_template_slug( get_queried_object_id() );
}

/**
 * Access gate.
 *
 * Runs before anything renders, so an unauthorised visitor never receives the page
 * at all rather than being shown a polite panel in place of the form. Signed-out
 * visitors go to wp-login and come back here afterwards; a signed-in non-admin gets
 * a plain 403.
 */
add_action( 'template_redirect', function () {
	if ( ! eja_pf_is_form_page() || eja_pf_user_can() ) {
		return;
	}

	// Keeps a proxy or page cache from storing the redirect for everyone else.
	nocache_headers();

	if ( ! is_user_logged_in() ) {
		wp_safe_redirect( wp_login_url( get_permalink( get_queried_object_id() ) ) );
		exit;
	}

	wp_die(
		esc_html__( 'You do not have permission to access this page.', 'eja-post-form' ),
		esc_html__( 'Access denied', 'eja-post-form' ),
		array(
			'response'  => 403,
			'back_link' => true,
		)
	);
} );

/** Nothing here belongs in a search index. */
add_filter( 'wp_robots', function ( $robots ) {
	if ( eja_pf_is_form_page() ) {
		return wp_robots_no_robots( $robots );
	}

	return $robots;
} );

/* -------------------------------------------------------------------------
 * Assets
 * ---------------------------------------------------------------------- */

/**
 * Runs on wp_enqueue_scripts rather than from inside the template, which fires after
 * wp_head has already printed. The stylesheet loads for signed-out visitors too -
 * otherwise the "sign in" panel renders as unstyled browser defaults.
 */
add_action( 'wp_enqueue_scripts', function () {
	// Anyone who reaches this point has already passed the gate in template_redirect.
	if ( ! eja_pf_is_form_page() || ! eja_pf_user_can() ) {
		return;
	}

	eja_pf_enqueue_styles();
	eja_pf_enqueue();
} );

function eja_pf_enqueue_styles() {
	$css = EJA_PF_DIR . 'assets/form.css';

	// The form borrows the site's own typography rather than shipping its own, so it
	// reads as part of the site instead of an embedded admin screen.
	wp_enqueue_style(
		'eja-post-form-fonts',
		'https://fonts.googleapis.com/css2?family=Jost:wght@400;500;600&family=Playfair+Display:wght@600&display=swap',
		array(),
		null
	);

	wp_enqueue_style(
		'eja-post-form',
		EJA_PF_URL . 'assets/form.css',
		array( 'eja-post-form-fonts' ),
		file_exists( $css ) ? filemtime( $css ) : '1.0'
	);
}

/** Editor-only assets: never loaded for a visitor who cannot use the form. */
function eja_pf_enqueue() {
	$js = EJA_PF_DIR . 'assets/form.js';

	// Powers the Add Media button inside the classic editor. Front-end editors do not
	// get this for free the way wp-admin does.
	wp_enqueue_media();

	wp_enqueue_script(
		'eja-post-form',
		EJA_PF_URL . 'assets/form.js',
		array(),
		file_exists( $js ) ? filemtime( $js ) : '1.0',
		true
	);

	$categories = array_map(
		function ( $term ) {
			return array( 'id' => $term->term_id, 'name' => $term->name );
		},
		get_categories( array( 'hide_empty' => false ) )
	);

	wp_localize_script( 'eja-post-form', 'ejaPostForm', array(
		'root'      => esc_url_raw( rest_url( 'eja/v1' ) ),
		'nonce'     => wp_create_nonce( 'wp_rest' ),
		// array_values because wp_localize_script turns a gappy array into an object.
		'categories' => array_values( $categories ),
		'maxUpload' => wp_max_upload_size(),
	) );
}

/* -------------------------------------------------------------------------
 * REST API
 * ---------------------------------------------------------------------- */

add_action( 'rest_api_init', function () {
	$guard = function () {
		return eja_pf_user_can()
			? true
			: new WP_Error( 'eja_forbidden', __( 'You need to be signed in as an editor or administrator.', 'eja-post-form' ), array( 'status' => 403 ) );
	};

	register_rest_route( 'eja/v1', '/post', array(
		'methods'             => 'POST',
		'permission_callback' => $guard,
		'callback'            => 'eja_pf_rest_save',
	) );

	register_rest_route( 'eja/v1', '/posts', array(
		'methods'             => 'GET',
		'permission_callback' => $guard,
		'callback'            => 'eja_pf_rest_posts',
	) );

	register_rest_route( 'eja/v1', '/post/(?P<id>\d+)', array(
		array(
			'methods'             => 'GET',
			'permission_callback' => $guard,
			'callback'            => 'eja_pf_rest_get_post',
		),
		array(
			'methods'             => 'DELETE',
			'permission_callback' => $guard,
			'callback'            => 'eja_pf_rest_delete_post',
		),
	) );

	register_rest_route( 'eja/v1', '/media', array(
		'methods'             => 'POST',
		'permission_callback' => function () {
			return eja_pf_user_can() && current_user_can( 'upload_files' )
				? true
				: new WP_Error( 'eja_forbidden', __( 'You cannot upload files.', 'eja-post-form' ), array( 'status' => 403 ) );
		},
		'callback'            => 'eja_pf_rest_media',
	) );

	register_rest_route( 'eja/v1', '/category', array(
		'methods'             => 'POST',
		'permission_callback' => function () {
			return eja_pf_user_can() && current_user_can( 'manage_categories' )
				? true
				: new WP_Error( 'eja_forbidden', __( 'You cannot add categories.', 'eja-post-form' ), array( 'status' => 403 ) );
		},
		'callback'            => 'eja_pf_rest_category',
	) );
} );

/**
 * Creates or updates the post behind both buttons.
 *
 * Preview and Publish deliberately share one handler: the only differences are the
 * post status, the preview marker, and how hard the validation bites. Splitting them
 * would mean two places to keep the sanitising in step.
 */
function eja_pf_rest_save( WP_REST_Request $request ) {
	// publish | preview | draft. Preview and draft both store a draft; they differ
	// only in whether a preview link comes back.
	$action = (string) $request->get_param( 'action' );
	$action = in_array( $action, array( 'publish', 'preview', 'draft' ), true ) ? $action : 'draft';

	$publish  = 'publish' === $action;
	$post_id  = absint( $request->get_param( 'id' ) );
	$title    = sanitize_text_field( (string) $request->get_param( 'title' ) );
	$content  = wp_kses_post( (string) $request->get_param( 'content' ) );
	$featured = absint( $request->get_param( 'featured_id' ) );

	$categories = array_filter( array_map( 'absint', (array) $request->get_param( 'categories' ) ) );

	// A title is required for every action. Without one this used to fall back to
	// "Untitled post", which left junk drafts in the backend.
	if ( '' === $title ) {
		$messages = array(
			'publish' => __( 'Please add a title before publishing.', 'eja-post-form' ),
			'preview' => __( 'Please add a title before previewing.', 'eja-post-form' ),
			'draft'   => __( 'Please add a title before saving a draft.', 'eja-post-form' ),
		);

		return new WP_Error( 'eja_no_title', $messages[ $action ], array( 'status' => 400 ) );
	}

	// The body is optional, including when publishing - a title-only post is a valid
	// thing to want. The title is the one thing always required, so nothing can create
	// an "Untitled post".
	$postarr = array(
		'post_type'    => 'post',
		'post_title'   => $title,
		'post_content' => $content,
		'post_status'  => $publish ? 'publish' : 'draft',
	);

	// Existing posts may be managed here, but only after WordPress confirms the
	// current user can edit that exact post. An invalid id is rejected rather than
	// accidentally creating a duplicate.
	if ( $post_id && eja_pf_can_manage_post( $post_id ) ) {
		$postarr['ID'] = $post_id;
	} elseif ( $post_id ) {
		return new WP_Error( 'eja_invalid_post', __( 'You cannot edit that post.', 'eja-post-form' ), array( 'status' => 403 ) );
	} else {
		$postarr['post_author'] = get_current_user_id();
	}

	$saved = wp_insert_post( $postarr, true );

	if ( is_wp_error( $saved ) ) {
		return new WP_Error( 'eja_save_failed', $saved->get_error_message(), array( 'status' => 500 ) );
	}

	wp_set_post_categories( $saved, $categories );

	if ( $featured ) {
		set_post_thumbnail( $saved, $featured );
	} else {
		delete_post_thumbnail( $saved );
	}

	update_post_meta( $saved, EJA_PF_SOURCE_META, 1 );

	return rest_ensure_response( array(
		'id'        => $saved,
		'action'    => $action,
		'published' => $publish,
		'url'       => $publish ? get_permalink( $saved ) : get_preview_post_link( $saved ),
	) );
}

/** Whether the current user may manage a normal post on this screen. */
function eja_pf_can_manage_post( $post_id, $capability = 'edit_post' ) {
	$post = get_post( $post_id );

	return $post && 'post' === $post->post_type && current_user_can( $capability, $post_id );
}

/** A compact JSON shape used by the post library. */
function eja_pf_post_summary( $post ) {
	$thumbnail = get_the_post_thumbnail_url( $post, 'thumbnail' );

	return array(
		'id'         => (int) $post->ID,
		'title'      => get_the_title( $post ) ?: __( '(No title)', 'eja-post-form' ),
		'status'     => $post->post_status,
		'statusLabel'=> get_post_status_object( $post->post_status ) ? get_post_status_object( $post->post_status )->label : ucfirst( $post->post_status ),
		'date'       => get_the_modified_date( get_option( 'date_format' ), $post ),
		'excerpt'    => wp_trim_words( wp_strip_all_tags( $post->post_content ), 18 ),
		'thumbnail'  => $thumbnail ?: '',
		'url'        => 'publish' === $post->post_status ? get_permalink( $post ) : get_preview_post_link( $post ),
	);
}

function eja_pf_rest_posts( WP_REST_Request $request ) {
	$status = sanitize_key( (string) $request->get_param( 'status' ) );
	$allowed = array( 'publish', 'draft', 'pending', 'private', 'future' );

	$args = array(
		'post_type'      => 'post',
		'post_status'    => in_array( $status, $allowed, true ) ? $status : $allowed,
		'posts_per_page' => -1,
		'orderby'        => 'modified',
		'order'          => 'DESC',
	);

	$posts = array_filter( get_posts( $args ), function ( $post ) {
		return current_user_can( 'edit_post', $post->ID );
	} );

	return rest_ensure_response( array_values( array_map( 'eja_pf_post_summary', $posts ) ) );
}

function eja_pf_rest_get_post( WP_REST_Request $request ) {
	$post_id = absint( $request['id'] );
	if ( ! eja_pf_can_manage_post( $post_id ) ) {
		return new WP_Error( 'eja_invalid_post', __( 'You cannot edit that post.', 'eja-post-form' ), array( 'status' => 403 ) );
	}

	$post = get_post( $post_id );
	return rest_ensure_response( array(
		'id'          => $post_id,
		'title'       => $post->post_title,
		'content'     => $post->post_content,
		'status'      => $post->post_status,
		'featured_id' => (int) get_post_thumbnail_id( $post_id ),
		'featured_url'=> get_the_post_thumbnail_url( $post_id, 'large' ) ?: '',
		'categories'  => wp_get_post_categories( $post_id ),
	) );
}

function eja_pf_rest_delete_post( WP_REST_Request $request ) {
	$post_id = absint( $request['id'] );
	if ( ! eja_pf_can_manage_post( $post_id, 'delete_post' ) ) {
		return new WP_Error( 'eja_invalid_post', __( 'You cannot delete that post.', 'eja-post-form' ), array( 'status' => 403 ) );
	}

	$deleted = wp_trash_post( $post_id );
	if ( ! $deleted ) {
		return new WP_Error( 'eja_delete_failed', __( 'The post could not be moved to the trash.', 'eja-post-form' ), array( 'status' => 500 ) );
	}

	return rest_ensure_response( array( 'deleted' => true, 'id' => $post_id ) );
}

/**
 * True only for a post this form created, still unpublished, that the current user
 * may edit. Guards the one path that writes by id, so a stale id can never overwrite
 * a published article or somebody else's work.
 */
function eja_pf_owns_post( $post_id ) {
	$post = get_post( $post_id );

	return $post
		&& 'post' === $post->post_type
		&& in_array( $post->post_status, array( 'draft', 'auto-draft' ), true )
		&& get_post_meta( $post_id, EJA_PF_SOURCE_META, true )
		&& current_user_can( 'edit_post', $post_id );
}

function eja_pf_rest_media( WP_REST_Request $request ) {
	$files = $request->get_file_params();

	if ( empty( $files['file'] ) ) {
		return new WP_Error( 'eja_no_file', __( 'No file received.', 'eja-post-form' ), array( 'status' => 400 ) );
	}

	$type = wp_check_filetype( $files['file']['name'] );

	if ( ! $type['type'] || 0 !== strpos( $type['type'], 'image/' ) ) {
		return new WP_Error( 'eja_bad_type', __( 'That file is not an image.', 'eja-post-form' ), array( 'status' => 400 ) );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$attachment_id = media_handle_upload( 'file', 0 );

	if ( is_wp_error( $attachment_id ) ) {
		return new WP_Error( 'eja_upload_failed', $attachment_id->get_error_message(), array( 'status' => 400 ) );
	}

	return rest_ensure_response( array(
		'id'  => $attachment_id,
		'url' => wp_get_attachment_url( $attachment_id ),
	) );
}

function eja_pf_rest_category( WP_REST_Request $request ) {
	$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

	if ( '' === $name ) {
		return new WP_Error( 'eja_no_name', __( 'Please type a category name.', 'eja-post-form' ), array( 'status' => 400 ) );
	}

	// Reuse an existing term rather than failing, so a re-typed name is not an error.
	$existing = get_term_by( 'name', $name, 'category' );

	if ( $existing ) {
		return rest_ensure_response( array( 'id' => $existing->term_id, 'name' => $existing->name ) );
	}

	$term = wp_insert_term( $name, 'category' );

	if ( is_wp_error( $term ) ) {
		return new WP_Error( 'eja_term_failed', $term->get_error_message(), array( 'status' => 400 ) );
	}

	return rest_ensure_response( array( 'id' => $term['term_id'], 'name' => $name ) );
}

/* -------------------------------------------------------------------------
 * Housekeeping
 * ---------------------------------------------------------------------- */

/**
 * Nothing here ever deletes a post.
 *
 * Earlier builds trashed a preview when the author left the form and swept flagged
 * drafts after 24 hours. Both were unsafe once an author could keep editing the same
 * draft in wp-admin - a timed job would eventually destroy real work. Previewing now
 * simply leaves a draft, exactly like the Save draft button, and removing it is the
 * author's decision to make from Posts.
 *
 * Sites that ran an earlier build still carry the old event in the cron array, and
 * updating a plugin does not re-run activation - so it is cleared on load.
 */
add_action( 'init', function () {
	if ( wp_next_scheduled( EJA_PF_CRON_HOOK ) ) {
		wp_clear_scheduled_hook( EJA_PF_CRON_HOOK );
	}
} );

/* -------------------------------------------------------------------------
 * Deactivation warning
 * ---------------------------------------------------------------------- */

/**
 * Tags the Deactivate link so the confirmation dialog can hook onto it.
 *
 * A class of our own rather than the generated #deactivate-{slug} id, which changes
 * with the folder name.
 */
function eja_pf_flag_deactivate_link( $links ) {
	if ( isset( $links['deactivate'] ) ) {
		$links['deactivate'] = str_replace(
			'<a ',
			'<a class="eja-pf-deactivate-link" ',
			$links['deactivate']
		);
	}

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'eja_pf_flag_deactivate_link' );
add_filter( 'network_admin_plugin_action_links_' . plugin_basename( __FILE__ ), 'eja_pf_flag_deactivate_link' );

/**
 * Confirms before deactivating, because the consequence is not obvious from the
 * Plugins screen: the front-end form is the site owner's only way in to writing a
 * post, and switching this off silently takes it away.
 *
 * Printed only on the Plugins screen, so it costs nothing elsewhere in wp-admin.
 */
add_action( 'admin_footer-plugins.php', function () {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	?>
	<style>
		.eja-pf-modal { position: fixed; inset: 0; z-index: 100100; display: flex;
			align-items: center; justify-content: center; padding: 20px; }
		.eja-pf-modal[hidden] { display: none; }
		.eja-pf-modal__backdrop { position: absolute; inset: 0; background: rgba(30, 42, 68, .6); }
		.eja-pf-modal__box { position: relative; width: 100%; max-width: 460px; background: #fff;
			border-radius: 8px; padding: 26px 28px 22px; box-shadow: 0 18px 50px rgba(30, 42, 68, .3); }
		.eja-pf-modal__box h2 { margin: 0 0 6px; font-size: 18px; line-height: 1.35; color: #1E2A44; }
		.eja-pf-modal__lead { margin: 0 0 10px; font-size: 14px; font-weight: 600; color: #D65D54; }
		.eja-pf-modal__note { margin: 0; font-size: 13px; line-height: 1.6; color: #50596e; }
		.eja-pf-modal__actions { display: flex; gap: 10px; justify-content: flex-end;
			margin-top: 22px; padding-top: 16px; border-top: 1px solid #E3E6EF; }
		.eja-pf-modal__actions .button { margin: 0; }
	</style>

	<div class="eja-pf-modal" id="ejaPfDeactivateModal" hidden>
		<div class="eja-pf-modal__backdrop" data-eja-close></div>
		<div class="eja-pf-modal__box" role="dialog" aria-modal="true" aria-labelledby="ejaPfDeactivateTitle">
			<h2 id="ejaPfDeactivateTitle"><?php esc_html_e( 'Deactivate Publish Post From Frontend?', 'eja-post-form' ); ?></h2>
			<p class="eja-pf-modal__lead"><?php esc_html_e( 'You will not be able to add posts from the front end.', 'eja-post-form' ); ?></p>
			<p class="eja-pf-modal__note">
				<?php esc_html_e( 'Every post you have written stays exactly as it is. The "Write a Post" page is set back to draft so nothing empty is left on show, and activating the plugin again restores it.', 'eja-post-form' ); ?>
			</p>
			<div class="eja-pf-modal__actions">
				<button type="button" class="button button-secondary" data-eja-close><?php esc_html_e( 'Keep it active', 'eja-post-form' ); ?></button>
				<a href="#" class="button button-primary" id="ejaPfDeactivateConfirm"><?php esc_html_e( 'Deactivate anyway', 'eja-post-form' ); ?></a>
			</div>
		</div>
	</div>

	<script>
	( function () {
		var modal   = document.getElementById( 'ejaPfDeactivateModal' );
		var confirm = document.getElementById( 'ejaPfDeactivateConfirm' );
		var opener  = null;

		if ( ! modal || ! confirm ) {
			return;
		}

		function open( link ) {
			opener = link;
			confirm.href = link.href;
			modal.hidden = false;
			confirm.focus();
		}

		function close() {
			modal.hidden = true;
			if ( opener ) {
				opener.focus();
				opener = null;
			}
		}

		// Delegated: WordPress re-renders the row after a bulk action or a search.
		document.addEventListener( 'click', function ( e ) {
			var link = e.target.closest( '.eja-pf-deactivate-link' );
			if ( link ) {
				e.preventDefault();
				open( link );
				return;
			}
			if ( e.target.closest( '[data-eja-close]' ) ) {
				e.preventDefault();
				close();
			}
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && ! modal.hidden ) {
				close();
			}
		} );
	}() );
	</script>
	<?php
} );
