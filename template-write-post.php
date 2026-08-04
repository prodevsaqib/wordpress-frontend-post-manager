<?php
/**
 * Front-end "Write a post" screen.
 *
 * Loaded via template_include from eja-post-form.php, so it renders inside the
 * theme's header/footer like any other page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Belt and braces: template_redirect already turned away anyone who is not a
// signed-in editor or administrator, but the template must not render the form if it is ever
// reached another way.
if ( ! eja_pf_user_can() ) {
	return;
}

// Assets are queued on wp_enqueue_scripts, not here - see eja-post-form.php.
get_header();
?>

<div class="eja-pf-page">
	<nav class="eja-pf-tabs" aria-label="<?php esc_attr_e( 'Post workspace', 'eja-post-form' ); ?>">
		<button type="button" class="eja-pf-tab eja-pf-tab-active" data-eja-tab="library"><?php esc_html_e( 'All posts', 'eja-post-form' ); ?></button>
		<button type="button" class="eja-pf-tab" data-eja-tab="editor"><?php esc_html_e( 'Write new post', 'eja-post-form' ); ?></button>
	</nav>

	<section id="ejaPostLibrary" class="eja-pf-library">
		<header class="eja-pf-library-header">
			<div><h1><?php esc_html_e( 'All posts', 'eja-post-form' ); ?></h1></div>
			<button type="button" class="eja-pf-new-btn" id="ejaNewPostBtn"><?php esc_html_e( '+ New post', 'eja-post-form' ); ?></button>
		</header>
		<div class="eja-pf-library-tools">
			<input type="search" id="ejaPostSearch" placeholder="<?php esc_attr_e( 'Search posts…', 'eja-post-form' ); ?>">
			<select id="ejaStatusFilter" aria-label="<?php esc_attr_e( 'Filter by status', 'eja-post-form' ); ?>">
				<option value=""><?php esc_html_e( 'All statuses', 'eja-post-form' ); ?></option><option value="publish"><?php esc_html_e( 'Published', 'eja-post-form' ); ?></option><option value="draft"><?php esc_html_e( 'Drafts', 'eja-post-form' ); ?></option>
			</select>
		</div>
		<div id="ejaPostList" class="eja-pf-post-list" aria-live="polite"></div>
	</section>

	<section id="ejaPostEditor" hidden>

	<header class="eja-pf-header">
		<div class="eja-pf-eyebrow" id="ejaEditorEyebrow"><?php esc_html_e( 'New Post', 'eja-post-form' ); ?></div>
		<h1 id="ejaEditorHeading"><?php esc_html_e( 'Write a post', 'eja-post-form' ); ?></h1>
		<p class="eja-pf-subtext">
			<?php esc_html_e( 'Give your post a title, then add your writing below. Everything except the title is optional - the field marked with', 'eja-post-form' ); ?>
			<span class="eja-pf-required-mark">*</span>
			<?php esc_html_e( 'is the only one you have to fill in.', 'eja-post-form' ); ?>
		</p>
	</header>

	<form id="ejaPostForm" novalidate>

		<div class="eja-pf-field">
			<label for="ejaTitle">
				<?php esc_html_e( 'Title', 'eja-post-form' ); ?> <span class="eja-pf-required-mark">*</span>
			</label>
			<input type="text" id="ejaTitle" placeholder="<?php esc_attr_e( 'Give your post a title', 'eja-post-form' ); ?>" autocomplete="off">
			<div class="eja-pf-error" id="ejaTitleError"><?php esc_html_e( 'Please add a title before publishing.', 'eja-post-form' ); ?></div>
		</div>

		<?php // Image and category sit side by side so the form fits without scrolling. ?>
		<div class="eja-pf-row">

		<div class="eja-pf-field">
			<label>
				<?php esc_html_e( 'Featured image', 'eja-post-form' ); ?>
				<span class="eja-pf-optional">(<?php esc_html_e( 'optional', 'eja-post-form' ); ?>)</span>
			</label>
			<div class="eja-pf-help"><?php esc_html_e( 'This image appears at the top of your post and in previews.', 'eja-post-form' ); ?></div>

			<div class="eja-pf-dropzone" id="ejaDropzone" role="button" tabindex="0">
				<div class="eja-pf-dropzone-icon" aria-hidden="true">&#128247;</div>
				<div class="eja-pf-dropzone-text">
					<strong><?php esc_html_e( 'Click to upload', 'eja-post-form' ); ?></strong>
					<?php esc_html_e( 'or drag an image here', 'eja-post-form' ); ?>
				</div>
			</div>
			<input type="file" id="ejaFeaturedInput" accept="image/*">

			<div class="eja-pf-preview-wrap" id="ejaPreviewWrap">
				<img id="ejaPreviewImg" alt="<?php esc_attr_e( 'Featured image preview', 'eja-post-form' ); ?>">
				<button type="button" class="eja-pf-remove-image" id="ejaRemoveImage"><?php esc_html_e( 'Remove', 'eja-post-form' ); ?></button>
			</div>
		</div>

		<div class="eja-pf-field">
			<label>
				<?php esc_html_e( 'Category', 'eja-post-form' ); ?>
				<span class="eja-pf-optional">(<?php esc_html_e( 'optional', 'eja-post-form' ); ?>)</span>
			</label>
			<div class="eja-pf-help"><?php esc_html_e( 'Pick a category so readers can find this post, or add a new one.', 'eja-post-form' ); ?></div>

			<div class="eja-pf-category-list" id="ejaCategoryList"></div>
			<div class="eja-pf-category-empty" id="ejaCategoryEmpty"><?php esc_html_e( 'No categories yet - add your first one below.', 'eja-post-form' ); ?></div>

			<?php if ( current_user_can( 'manage_categories' ) ) : ?>
				<div class="eja-pf-add-category-row">
					<input type="text" id="ejaNewCategory" placeholder="<?php esc_attr_e( 'Add a new category', 'eja-post-form' ); ?>" autocomplete="off">
					<button type="button" class="eja-pf-add-category-btn" id="ejaAddCategoryBtn"><?php esc_html_e( 'Add', 'eja-post-form' ); ?></button>
				</div>
			<?php endif; ?>
		</div>

		</div><!-- .eja-pf-row -->

		<div class="eja-pf-field">
			<label for="ejaEditor">
				<?php esc_html_e( 'Content', 'eja-post-form' ); ?>
				<span class="eja-pf-optional">(<?php esc_html_e( 'optional', 'eja-post-form' ); ?>)</span>
			</label>

			<?php
			/*
			 * WordPress's own classic editor rather than a hand-rolled contenteditable:
			 * the same toolbar, Add Media flow and paste handling the client would meet
			 * in wp-admin, and its output already matches what wp_kses_post allows.
			 */
			wp_editor(
				'',
				'ejaEditor',
				array(
					'textarea_name' => 'eja_content',
					'media_buttons' => true,
					'teeny'         => false,
					// No Code/Text tab: the author does not write HTML, and WordPress
					// only renders the Visual/Code switcher when quicktags is on.
					'quicktags'     => false,
					'default_editor' => 'tinymce',
					'textarea_rows' => 10,
					'editor_class'  => 'eja-pf-editor-area',
					'tinymce'       => array(
						'height'   => 240,
						'toolbar1' => 'formatselect,bold,italic,underline,strikethrough,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,removeformat,undo,redo',
						'toolbar2' => '',
					),
				)
			);
			?>

			<div class="eja-pf-meta-row">
				<span class="eja-pf-counter" id="ejaCounter"></span>
			</div>

		</div>

		<div class="eja-pf-footer">
			<div class="eja-pf-footer-buttons">
				<button type="button" class="eja-pf-draft-btn" id="ejaDraftBtn"><?php esc_html_e( 'Save draft', 'eja-post-form' ); ?></button>
				<button type="button" class="eja-pf-preview-btn" id="ejaPreviewBtn"><?php esc_html_e( 'Preview', 'eja-post-form' ); ?></button>
				<button type="submit" class="eja-pf-publish"><?php esc_html_e( 'Publish post', 'eja-post-form' ); ?></button>
			</div>
		</div>

	</form>
	</section>

</div>

<div class="eja-pf-confirm" id="ejaDeleteModal" hidden>
	<div class="eja-pf-confirm-backdrop" data-eja-delete-cancel></div>
	<div class="eja-pf-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="ejaDeleteTitle" aria-describedby="ejaDeleteMessage">
		<div class="eja-pf-confirm-icon" aria-hidden="true">!</div>
		<h2 id="ejaDeleteTitle"><?php esc_html_e( 'Delete this post?', 'eja-post-form' ); ?></h2>
		<p id="ejaDeleteMessage"><?php esc_html_e( 'This post will be moved to the trash.', 'eja-post-form' ); ?></p>
		<div class="eja-pf-confirm-actions">
			<button type="button" class="eja-pf-confirm-cancel" data-eja-delete-cancel><?php esc_html_e( 'Keep post', 'eja-post-form' ); ?></button>
			<button type="button" class="eja-pf-confirm-delete" id="ejaConfirmDelete">
				<span class="eja-pf-delete-spinner" aria-hidden="true"></span>
				<span id="ejaDeleteButtonText"><?php esc_html_e( 'Delete post', 'eja-post-form' ); ?></span>
			</button>
		</div>
	</div>
</div>

<div class="eja-pf-toast" id="ejaToast" role="status" aria-live="polite">
	<span class="eja-pf-dot"></span>
	<span id="ejaToastText"></span>
	<a id="ejaToastLink" href="#" target="_blank" rel="noopener"><?php esc_html_e( 'View post', 'eja-post-form' ); ?></a>
</div>

<?php
get_footer();
