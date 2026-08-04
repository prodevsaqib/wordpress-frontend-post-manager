/**
 * Front-end post form.
 *
 * Preview writes a real draft so the post renders through the actual theme and opens
 * it in a new tab. The draft is left in place afterwards - nothing here deletes a
 * post. Repeated previews reuse the same post id instead of stacking up drafts.
 *
 * The content field is WordPress's classic editor (wp_editor), so the body has to be
 * read through the TinyMCE API while the Visual tab is active and straight off the
 * textarea once the author switches to Text.
 */
( function () {
	'use strict';

	var cfg = window.ejaPostForm;
	var form = document.getElementById( 'ejaPostForm' );

	if ( ! cfg || ! form ) {
		return;
	}

	var EDITOR_ID = 'ejaEditor';

	var titleInput   = document.getElementById( 'ejaTitle' );
	var titleError   = document.getElementById( 'ejaTitleError' );
	var counter      = document.getElementById( 'ejaCounter' );
	var previewBtn   = document.getElementById( 'ejaPreviewBtn' );
	var draftBtn     = document.getElementById( 'ejaDraftBtn' );
	var publishBtn   = form.querySelector( '.eja-pf-publish' );
	var library      = document.getElementById( 'ejaPostLibrary' );
	var editorPanel  = document.getElementById( 'ejaPostEditor' );
	var postList     = document.getElementById( 'ejaPostList' );
	var postSearch   = document.getElementById( 'ejaPostSearch' );
	var statusFilter = document.getElementById( 'ejaStatusFilter' );
	var newPostBtn   = document.getElementById( 'ejaNewPostBtn' );
	var tabs          = document.querySelectorAll( '[data-eja-tab]' );
	var editorHeading = document.getElementById( 'ejaEditorHeading' );
	var editorEyebrow = document.getElementById( 'ejaEditorEyebrow' );
	var deleteModal   = document.getElementById( 'ejaDeleteModal' );
	var confirmDelete = document.getElementById( 'ejaConfirmDelete' );
	var deleteButtonText = document.getElementById( 'ejaDeleteButtonText' );

	var dropzone      = document.getElementById( 'ejaDropzone' );
	var featuredInput = document.getElementById( 'ejaFeaturedInput' );
	var previewWrap   = document.getElementById( 'ejaPreviewWrap' );
	var previewImg    = document.getElementById( 'ejaPreviewImg' );
	var removeImage   = document.getElementById( 'ejaRemoveImage' );

	var categoryList   = document.getElementById( 'ejaCategoryList' );
	var categoryEmpty  = document.getElementById( 'ejaCategoryEmpty' );
	var newCategory    = document.getElementById( 'ejaNewCategory' );
	var addCategoryBtn = document.getElementById( 'ejaAddCategoryBtn' );

	var toast     = document.getElementById( 'ejaToast' );
	var toastText = document.getElementById( 'ejaToastText' );
	var toastLink = document.getElementById( 'ejaToastLink' );

	// The draft this form is working on. Saving or previewing again reuses it rather
	// than creating duplicates; it is cleared once the post goes live.
	var currentPostId = null;
	var featuredId    = 0;
	var busy          = false;
	// Errors stay quiet until a field has been left or a submit attempted; after
	// that they update on every keystroke.
	var touched = { title: false };

	var categories = Array.isArray( cfg.categories ) ? cfg.categories.slice() : [];
	var selected   = new Set();
	var posts      = [];
	var pendingDeleteId = 0;
	var deleting = false;

	/* ----------------------------------------------------------- post library */

	function switchView( view ) {
		var editing = 'editor' === view;
		var pageTop = document.querySelector( '.eja-pf-page' ).getBoundingClientRect().top + window.pageYOffset;
		if ( ! editing ) {
			// Do not carry an empty new-post validation error into the next edit.
			touched.title = false;
			titleInput.classList.remove( 'eja-pf-invalid' );
			titleError.classList.remove( 'eja-pf-show' );
		}
		library.hidden = editing;
		editorPanel.hidden = ! editing;
		tabs.forEach( function ( tab ) {
			tab.classList.toggle( 'eja-pf-tab-active', tab.dataset.ejaTab === view );
		} );
		// Keep the workspace navigation anchored in the same viewport position. A
		// smooth scroll here made the differently sized views appear to jerk.
		if ( window.pageYOffset > pageTop ) {
			window.scrollTo( 0, pageTop );
		}
	}

	function escapeHtml( value ) {
		var node = document.createElement( 'div' );
		node.textContent = value || '';
		return node.innerHTML;
	}

	function renderPosts() {
		var query = ( postSearch.value || '' ).toLowerCase();
		var status = statusFilter.value;
		var visible = posts.filter( function ( post ) {
			return ( ! status || post.status === status ) && ( ! query || post.title.toLowerCase().indexOf( query ) !== -1 );
		} );

		if ( ! visible.length ) {
			postList.innerHTML = '<div class="eja-pf-empty-posts"><strong>No posts found</strong><span>Try another filter or create a new post.</span></div>';
			return;
		}

		postList.innerHTML = visible.map( function ( post ) {
			var image = post.thumbnail ? '<img src="' + escapeHtml( post.thumbnail ) + '" alt="">' : '<span class="eja-pf-post-placeholder" aria-hidden="true">✎</span>';
			return '<article class="eja-pf-post-card" data-post-id="' + post.id + '">' + image +
				'<div class="eja-pf-post-info"><div class="eja-pf-post-meta"><span class="eja-pf-status eja-pf-status-' + escapeHtml( post.status ) + '">' + escapeHtml( post.statusLabel ) + '</span><span>Updated ' + escapeHtml( post.date ) + '</span></div>' +
				'<h2>' + escapeHtml( post.title ) + '</h2><p>' + escapeHtml( post.excerpt || 'No content yet.' ) + '</p></div>' +
				'<div class="eja-pf-post-actions"><button type="button" data-action="edit">Edit</button>' +
				( post.url ? '<a href="' + escapeHtml( post.url ) + '" target="_blank" rel="noopener">View</a>' : '' ) +
				'<button type="button" class="eja-pf-delete" data-action="delete">Delete</button></div></article>';
		} ).join( '' );
	}

	function loadPosts() {
		// Retain the existing cards during refresh. Replacing a tall list with one
		// short loading row caused a visible layout jump when returning from editor.
		if ( ! posts.length ) {
			postList.innerHTML = '<div class="eja-pf-loading">Loading posts…</div>';
		}
		return api( '/posts' ).then( function ( result ) {
			posts = result;
			renderPosts();
		} ).catch( function ( err ) {
			postList.innerHTML = '<div class="eja-pf-empty-posts">' + escapeHtml( err.message ) + '</div>';
		} );
	}

	function startNewPost() {
		currentPostId = null;
		resetForm();
		editorEyebrow.textContent = 'New post';
		editorHeading.textContent = 'Write a post';
		publishBtn.textContent = 'Publish post';
		previewBtn.hidden = false;
		switchView( 'editor' );
		titleInput.focus();
	}

	function editPost( id, trigger ) {
		if ( trigger.classList.contains( 'eja-pf-action-loading' ) ) { return; }
		trigger.classList.add( 'eja-pf-action-loading' );
		trigger.disabled = true;
		trigger.innerHTML = '<span class="eja-pf-action-spinner" aria-hidden="true"></span><span>Loading…</span>';
		api( '/post/' + id ).then( function ( post ) {
			currentPostId = post.id;
			titleInput.value = post.title;
			// The new-post form may previously have been blurred while empty. Clear
			// that stale state now that a valid saved title has been loaded.
			touched.title = false;
			checkTitle( false );
			setContent( post.content || '' );
			selected = new Set( post.categories || [] );
			renderCategories();
			if ( post.featured_id && post.featured_url ) {
				featuredId = post.featured_id;
				previewImg.src = post.featured_url;
				previewWrap.classList.add( 'eja-pf-show' );
				dropzone.style.display = 'none';
			} else { clearFeatured(); }
			editorEyebrow.textContent = 'Edit post';
			editorHeading.textContent = post.title || 'Edit post';
			publishBtn.textContent = 'Publish changes';
			// Previewing is implemented by saving a draft. Hiding it for an already
			// published post prevents a harmless-looking preview from unpublishing it.
			previewBtn.hidden = 'publish' === post.status;
			updateCounter();
			switchView( 'editor' );
		} ).catch( function ( err ) {
			showToast( err.message, true );
		} ).finally( function () {
			trigger.classList.remove( 'eja-pf-action-loading' );
			trigger.disabled = false;
			trigger.textContent = 'Edit';
		} );
	}

	tabs.forEach( function ( tab ) {
		tab.addEventListener( 'click', function () {
			if ( 'editor' === tab.dataset.ejaTab ) { startNewPost(); } else { switchView( 'library' ); loadPosts(); }
		} );
	} );
	newPostBtn.addEventListener( 'click', startNewPost );
	postSearch.addEventListener( 'input', renderPosts );
	statusFilter.addEventListener( 'change', renderPosts );
	postList.addEventListener( 'click', function ( event ) {
		var action = event.target.closest( '[data-action]' );
		var card = event.target.closest( '[data-post-id]' );
		if ( ! action || ! card ) { return; }
		var id = parseInt( card.dataset.postId, 10 );
		if ( 'edit' === action.dataset.action ) { editPost( id, action ); return; }
		if ( 'delete' === action.dataset.action ) {
			pendingDeleteId = id;
			deleteModal.hidden = false;
			document.body.classList.add( 'eja-pf-modal-open' );
			confirmDelete.focus();
		}
	} );

	function closeDeleteModal() {
		if ( deleting ) { return; }
		deleteModal.hidden = true;
		pendingDeleteId = 0;
		document.body.classList.remove( 'eja-pf-modal-open' );
	}

	deleteModal.querySelectorAll( '[data-eja-delete-cancel]' ).forEach( function ( button ) {
		button.addEventListener( 'click', closeDeleteModal );
	} );
	window.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && ! deleteModal.hidden ) { closeDeleteModal(); }
	} );
	confirmDelete.addEventListener( 'click', function () {
		var id = pendingDeleteId;
		if ( deleting || ! id ) { return; }
		deleting = true;
		confirmDelete.disabled = true;
		deleteModal.classList.add( 'eja-pf-is-deleting' );
		deleteButtonText.textContent = 'Deleting…';

		api( '/post/' + id, { method: 'DELETE' } ).then( function () {
			posts = posts.filter( function ( post ) { return post.id !== id; } );
			renderPosts();
			deleting = false;
			deleteModal.classList.remove( 'eja-pf-is-deleting' );
			confirmDelete.disabled = false;
			deleteButtonText.textContent = 'Delete post';
			closeDeleteModal();
			showToast( 'Post moved to trash.' );
		} ).catch( function ( err ) {
			deleting = false;
			deleteModal.classList.remove( 'eja-pf-is-deleting' );
			confirmDelete.disabled = false;
			deleteButtonText.textContent = 'Try again';
			showToast( err.message, true );
		} );
	} );
	loadPosts();

	/* ----------------------------------------------------------------- editor */

	function editor() {
		var ed = window.tinymce && window.tinymce.get( EDITOR_ID );

		return ed && ! ed.isHidden() ? ed : null;
	}

	function textarea() {
		return document.getElementById( EDITOR_ID );
	}

	function getContent() {
		var ed = editor();

		if ( ed ) {
			return ed.getContent();
		}

		var ta = textarea();

		return ta ? ta.value : '';
	}

	function setContent( html ) {
		var ed = editor();

		if ( ed ) {
			ed.setContent( html );
		}

		var ta = textarea();

		if ( ta ) {
			ta.value = html;
		}
	}

	/** Plain text behind the markup - what "is there any content?" actually means. */
	function getContentText() {
		var box = document.createElement( 'div' );
		box.innerHTML = getContent();

		return ( box.textContent || '' ).replace( / /g, ' ' ).trim();
	}

	/* ------------------------------------------------------------------- REST */

	function api( path, options ) {
		options = options || {};
		options.headers = options.headers || {};
		options.headers['X-WP-Nonce'] = cfg.nonce;
		options.credentials = 'same-origin';

		return fetch( cfg.root + path, options ).then( function ( res ) {
			return res.json().then( function ( body ) {
				if ( ! res.ok ) {
					throw new Error( ( body && body.message ) || 'Something went wrong. Please try again.' );
				}
				return body;
			} ).catch( function ( err ) {
				// A non-JSON body means a PHP error or an auth redirect, not a normal failure.
				if ( err instanceof SyntaxError ) {
					throw new Error( 'The server returned an unexpected response. Are you still signed in?' );
				}
				throw err;
			} );
		} );
	}

	function save( action ) {
		return api( '/post', {
			method:  'POST',
			headers: { 'Content-Type': 'application/json' },
			body:    JSON.stringify( {
				id:          currentPostId || 0,
				action:      action,
				title:       titleInput.value.trim(),
				content:     getContent(),
				featured_id: featuredId,
				categories:  Array.from( selected )
			} )
		} );
	}

	/* ------------------------------------------ real-time validation + counter */

	function checkTitle( force ) {
		var ok   = '' !== titleInput.value.trim();
		var show = ! ok && ( force || touched.title );

		titleInput.classList.toggle( 'eja-pf-invalid', show );
		titleError.classList.toggle( 'eja-pf-show', show );

		return ok;
	}

	function updateCounter() {
		if ( ! counter ) {
			return;
		}

		var text  = getContentText();
		var words = text ? text.split( /\s+/ ).length : 0;

		counter.textContent = words + ( 1 === words ? ' word' : ' words' ) + ' · ' + text.length + ' characters';
	}

	// The body is optional, so typing in it only updates the counter - there is
	// nothing to validate.
	function onContentInput() {
		updateCounter();
	}

	titleInput.addEventListener( 'input', function () {
		checkTitle( false );
	} );

	titleInput.addEventListener( 'blur', function () {
		touched.title = true;
		checkTitle( false );
	} );

	/**
	 * TinyMCE boots after this script runs, so the listeners are attached once it
	 * exists rather than assuming it already does.
	 */
	function bindEditor() {
		var ed = window.tinymce && window.tinymce.get( EDITOR_ID );

		if ( ! ed ) {
			return false;
		}

		ed.on( 'keyup change SetContent NodeChange undo redo', onContentInput );
		return true;
	}

	if ( ! bindEditor() ) {
		var tries = 0;
		var poll  = window.setInterval( function () {
			if ( bindEditor() || ++tries > 60 ) {
				window.clearInterval( poll );
				updateCounter();
			}
		}, 150 );
	}

	// The Text tab is a plain textarea, outside TinyMCE's event stream.
	if ( textarea() ) {
		textarea().addEventListener( 'input', onContentInput );
	}

	updateCounter();

	/* ---------------------------------------------------------- featured image */

	function checkSize( file ) {
		if ( cfg.maxUpload && file.size > cfg.maxUpload ) {
			showToast( 'That image is larger than this site allows (' + Math.round( cfg.maxUpload / 1048576 ) + ' MB).', true );
			return false;
		}
		return true;
	}

	function uploadImage( file ) {
		var data = new FormData();
		data.append( 'file', file );

		return api( '/media', { method: 'POST', body: data } );
	}

	function handleFeatured( file ) {
		if ( ! file || ! checkSize( file ) ) {
			return;
		}

		// Show the local file straight away; swap in the stored URL once it lands.
		previewImg.src = URL.createObjectURL( file );
		previewWrap.classList.add( 'eja-pf-show' );
		dropzone.style.display = 'none';

		uploadImage( file ).then( function ( media ) {
			featuredId = media.id;
			previewImg.src = media.url;
		} ).catch( function ( err ) {
			clearFeatured();
			showToast( err.message, true );
		} );
	}

	function clearFeatured() {
		featuredId = 0;
		previewImg.removeAttribute( 'src' );
		previewWrap.classList.remove( 'eja-pf-show' );
		// Cleared, not set to block: the dropzone is display:flex in the stylesheet and
		// block would leave its icon and label top-aligned instead of centred.
		dropzone.style.display = '';
		featuredInput.value = '';
	}

	dropzone.addEventListener( 'click', function () {
		featuredInput.click();
	} );

	dropzone.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' === e.key || ' ' === e.key ) {
			e.preventDefault();
			featuredInput.click();
		}
	} );

	dropzone.addEventListener( 'dragover', function ( e ) {
		e.preventDefault();
		dropzone.classList.add( 'eja-pf-dragover' );
	} );

	dropzone.addEventListener( 'dragleave', function () {
		dropzone.classList.remove( 'eja-pf-dragover' );
	} );

	dropzone.addEventListener( 'drop', function ( e ) {
		e.preventDefault();
		dropzone.classList.remove( 'eja-pf-dragover' );
		handleFeatured( e.dataTransfer.files[0] );
	} );

	featuredInput.addEventListener( 'change', function ( e ) {
		handleFeatured( e.target.files[0] );
	} );

	removeImage.addEventListener( 'click', clearFeatured );

	/* -------------------------------------------------------------- categories */

	function renderCategories() {
		categoryList.innerHTML = '';
		categoryEmpty.classList.toggle( 'eja-pf-show', 0 === categories.length );

		categories.forEach( function ( cat ) {
			var pill = document.createElement( 'button' );
			pill.type = 'button';
			pill.className = 'eja-pf-category-pill' + ( selected.has( cat.id ) ? ' eja-pf-selected' : '' );
			pill.textContent = cat.name;
			pill.setAttribute( 'aria-pressed', selected.has( cat.id ) ? 'true' : 'false' );

			pill.addEventListener( 'click', function () {
				if ( selected.has( cat.id ) ) {
					selected.delete( cat.id );
				} else {
					selected.add( cat.id );
				}
				renderCategories();
			} );

			categoryList.appendChild( pill );
		} );
	}

	function addCategory() {
		var name = newCategory.value.trim();

		if ( '' === name ) {
			return;
		}

		api( '/category', {
			method:  'POST',
			headers: { 'Content-Type': 'application/json' },
			body:    JSON.stringify( { name: name } )
		} ).then( function ( term ) {
			if ( ! categories.some( function ( c ) { return c.id === term.id; } ) ) {
				categories.push( term );
			}
			selected.add( term.id );
			newCategory.value = '';
			renderCategories();
			newCategory.focus();
		} ).catch( function ( err ) {
			showToast( err.message, true );
		} );
	}

	if ( addCategoryBtn ) {
		addCategoryBtn.addEventListener( 'click', addCategory );
		newCategory.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key ) {
				e.preventDefault();
				addCategory();
			}
		} );
	}

	renderCategories();

	/* ------------------------------------------------------------------ submit */

	/** The title is the only required field; the body may be empty. */
	function validate() {
		touched.title = true;

		if ( checkTitle( true ) ) {
			return true;
		}

		titleInput.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		titleInput.focus();

		return false;
	}

	function setBusy( state ) {
		busy = state;
		previewBtn.disabled = state;
		publishBtn.disabled = state;

		if ( draftBtn ) {
			draftBtn.disabled = state;
		}
	}

	/** Every action needs a title, so nothing can create an "Untitled post". */
	function requireTitle( message ) {
		touched.title = true;

		if ( checkTitle( true ) ) {
			return true;
		}

		titleInput.focus();
		titleInput.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		showToast( message, true );

		return false;
	}

	if ( draftBtn ) {
		draftBtn.addEventListener( 'click', function () {
			if ( busy || ! requireTitle( 'Add a title before saving a draft.' ) ) {
				return;
			}

			setBusy( true );

			save( 'draft' ).then( function ( res ) {
				// Kept, not cleared: the author is still working, and the next save
				// should update this same draft rather than make another one.
				currentPostId = res.id;
				showToast( 'Saved as draft.' );
				previewBtn.hidden = false;
				loadPosts();
			} ).catch( function ( err ) {
				showToast( err.message, true );
			} ).finally( function () {
				setBusy( false );
			} );
		} );
	}

	previewBtn.addEventListener( 'click', function () {
		if ( busy ) {
			return;
		}

		// Checked before the tab is opened, otherwise an invalid preview leaves a
		// blank window behind.
		if ( ! requireTitle( 'Add a title before previewing.' ) ) {
			return;
		}

		// The tab has to be opened inside the click itself - opening it after the
		// request resolves trips every popup blocker.
		var tab = window.open( '', '_blank' );

		setBusy( true );

		save( 'preview' ).then( function ( res ) {
			// Previewing saves a draft and leaves it there; nothing is removed later.
			currentPostId = res.id;

			if ( tab ) {
				tab.location.href = res.url;
			} else {
				showToast( 'Allow pop-ups for this site to open the preview.', true );
			}
		} ).catch( function ( err ) {
			if ( tab ) {
				tab.close();
			}
			showToast( err.message, true );
		} ).finally( function () {
			setBusy( false );
		} );
	} );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();

		if ( busy || ! validate() ) {
			return;
		}

		setBusy( true );

		save( 'publish' ).then( function ( res ) {
			// The form starts fresh, so the next save must not reuse the live post.
			currentPostId = null;
			showToast( 'Post published.', false, res.url );
			resetForm();
			loadPosts();
			switchView( 'library' );
		} ).catch( function ( err ) {
			showToast( err.message, true );
		} ).finally( function () {
			setBusy( false );
		} );
	} );

	/* ------------------------------------------------------ leaving the page */

	/**
	 * Nothing is discarded on unload. A preview is a saved draft like any other, so
	 * leaving simply leaves it in Posts. The only warning is the browser's own, and
	 * only when there is unsaved typing to lose.
	 */
	window.addEventListener( 'beforeunload', function ( e ) {
		var dirty = '' !== titleInput.value.trim() || '' !== getContentText();

		if ( dirty && ! busy ) {
			e.preventDefault();
			// Chrome requires returnValue to be set for the native prompt to show.
			e.returnValue = '';
		}
	} );

	/* -------------------------------------------------------------------- misc */

	var toastTimer;

	function showToast( message, isError, link ) {
		toastText.textContent = message;
		toast.classList.toggle( 'eja-pf-error-toast', !! isError );

		if ( link ) {
			toastLink.href = link;
			toastLink.hidden = false;
		} else {
			toastLink.hidden = true;
		}

		toast.classList.add( 'eja-pf-show' );
		window.clearTimeout( toastTimer );
		toastTimer = window.setTimeout( function () {
			toast.classList.remove( 'eja-pf-show' );
		}, isError || link ? 6000 : 3000 );
	}

	function resetForm() {
		currentPostId = null;
		titleInput.value = '';
		setContent( '' );
		clearFeatured();
		selected.clear();
		renderCategories();
		touched.title = false;
		checkTitle( false );
		updateCounter();
	}
}() );
