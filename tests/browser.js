/**
 * Browser tests for Gallery for Immich, run by tests/run.js after the HTTP tests.
 *
 * Uses Playwright from node_modules (it comes with @wordpress/scripts) with the installed Google
 * Chrome: `chromium.launch( { channel: 'chrome' } )`. The Chromium build that Playwright downloads
 * itself is not needed.
 */

const path = require( 'path' );

const ADMIN = { login: 'admin', password: 'password' };

/**
 * @param {Object}   ctx
 * @param {Object}   ctx.setup        Output of tests/setup.php.
 * @param {Function} ctx.check        check( name, ok, detail ).
 * @param {Function} ctx.setSection   Starts a new section in the report.
 * @param {Function} ctx.setVideoMode Switches the plugin's video mode.
 * @param {string}   ctx.baseUrl      WordPress address.
 */
module.exports = async function browserTests( { setup, check, setSection, setVideoMode, baseUrl } ) {
	setSection( 'Browser' );
	let chromium;
	try {
		( { chromium } = require( path.resolve( __dirname, '../node_modules/playwright' ) ) );
	} catch ( e ) {
		check( 'Playwright is installed (npm install)', false, e.message );
		return;
	}

	let browser;
	try {
		browser = await chromium.launch( { channel: 'chrome' } );
	} catch ( e ) {
		check( 'Google Chrome can be started', false, e.message.split( '\n' )[ 0 ] );
		return;
	}

	try {
		await lightboxTests( browser, setup, check, setSection, baseUrl );
		await videoTests( browser, 'Chrome', setup, check, setSection, setVideoMode );
		await livePhotoTests( browser, setup, check, setSection, setVideoMode );
		await settingsTests( browser, check, setSection, baseUrl );
		await editorTests( browser, check, setSection, baseUrl );
	} finally {
		await browser.close();
	}

	// Safari's engine, for video playback. Each Playwright version needs its own WebKit download,
	// so after updating the development packages it is missing until it is installed; report
	// that, instead of quietly testing less.
	const { webkit } = require( path.resolve( __dirname, '../node_modules/playwright' ) );
	const safari = await webkit.launch().catch( () => null );
	if ( ! safari ) {
		setSection( 'Browser: video (WebKit)' );
		check( 'Playwright\'s WebKit is installed', false, 'run: npx playwright install webkit' );
	} else {
		try {
			await videoTests( safari, 'WebKit', setup, check, setSection, setVideoMode );
		} finally {
			await safari.close();
		}
	}
};

/** A new page that collects JavaScript errors. */
async function newPage( context ) {
	const page = await context.newPage();
	page.jsErrors = [];
	page.on( 'pageerror', ( e ) => page.jsErrors.push( e.message ) );
	return page;
}

async function logIn( context, baseUrl ) {
	const page = await context.newPage();
	await page.goto( `${ baseUrl }/wp-login.php` );
	await page.fill( '#user_login', ADMIN.login );
	await page.fill( '#user_pass', ADMIN.password );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
	await page.close();
}

const imageLoaded = ( page, selector ) =>
	page.waitForFunction(
		( sel ) => {
			const img = document.querySelector( sel );
			return img && img.complete && img.naturalWidth > 0;
		},
		selector,
		{ timeout: 15000 }
	).then( () => true, () => false );

async function lightboxTests( browser, setup, check, setSection, baseUrl ) {
	setSection( 'Browser: lightbox' );
	const context = await browser.newContext();
	const page = await newPage( context );
	await page.goto( setup.pages.public.url );

	const thumbs = await page.$$( '.immich-album-grid .immich-lightbox' );
	check( 'album page shows photos', thumbs.length >= 3, `${ thumbs.length } photos` );
	check( 'the grid thumbnails load', await imageLoaded( page, '.immich-album-grid img' ) );

	await thumbs[ 0 ].click();
	const opened = await page.waitForSelector( '.glightbox-container .gslide.current img', { timeout: 10000 } ).then( () => true, () => false );
	check( 'clicking a photo opens the lightbox', opened );
	check( 'the lightbox shows the photo', opened && await imageLoaded( page, '.glightbox-container .gslide.current img' ) );

	const currentIndex = () => page.evaluate( () => [ ...document.querySelectorAll( '.glightbox-container .gslide' ) ].findIndex( ( s ) => s.classList.contains( 'current' ) ) );
	const first = await currentIndex();
	await page.keyboard.press( 'ArrowRight' );
	await page.waitForTimeout( 800 );
	check( 'the arrow key goes to the next photo', ( await currentIndex() ) === first + 1, `slide ${ first } → ${ await currentIndex() }` );

	await page.keyboard.press( 'Escape' );
	const closed = await page.waitForSelector( '.glightbox-container', { state: 'detached', timeout: 5000 } ).then( () => true, () => false );
	check( 'Escape closes the lightbox', closed );
	check( 'no JavaScript errors on the album page', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );

	// A single photo reserves its space: width and height match the photo's real proportions.
	const photo = await newPage( context );
	await photo.goto( setup.pages.photo.url );
	check( 'a single photo loads', await imageLoaded( photo, '.immich-single-photo img' ) );
	const ratio = await photo.evaluate( () => {
		const img = document.querySelector( '.immich-single-photo img' );
		return img && {
			attr: img.getAttribute( 'width' ) / img.getAttribute( 'height' ),
			real: img.naturalWidth / img.naturalHeight,
			shown: img.getBoundingClientRect().width,
		};
	} );
	check( 'its width and height have the proportions of the photo', ratio && Math.abs( ratio.attr / ratio.real - 1 ) < 0.02, JSON.stringify( ratio ) );
	check( 'it is shown at size="400"', ratio && Math.round( ratio.shown ) === 400, JSON.stringify( ratio ) );
	await photo.click( '.immich-single-photo .immich-lightbox' );
	check( 'clicking it opens the lightbox', await photo.waitForSelector( '.glightbox-container .gslide.current img', { timeout: 10000 } ).then( () => true, () => false ) );
	check( 'no JavaScript errors on the photo page', photo.jsErrors.length === 0, photo.jsErrors.join( '; ' ) );

	await context.close();
}

async function videoTests( browser, engine, setup, check, setSection, setVideoMode ) {
	setSection( `Browser: video (${ engine })` );
	if ( ! setup.pages.video_public ) {
		check( 'Immich has a video to test with', false, 'no video found' );
		return;
	}

	for ( const mode of [ 'fopen', 'shared' ] ) {
		setVideoMode( mode );
		const context = await browser.newContext();
		const page = await newPage( context );
		await page.goto( setup.pages.video_public.url );
		await page.click( '.immich-video-thumb' );
		const plays = await page.waitForFunction( () => {
			const video = document.querySelector( '.glightbox-container .gslide.current video' );
			return video && ! video.paused && video.currentTime > 0;
		}, null, { timeout: 15000 } ).then( () => true, () => false );
		check( `mode "${ mode }": the video starts playing in the lightbox`, plays );
		const measure = () => page.evaluate( () => {
			const video = document.querySelector( '.glightbox-container .gslide.current video' );
			const r = video && video.getBoundingClientRect();
			const area = video && video.closest( '.gslide-inline' ).getBoundingClientRect();
			return r && { top: Math.round( r.top ), bottom: Math.round( r.bottom ), left: Math.round( r.left ), right: Math.round( r.right ), vw: innerWidth, vh: innerHeight,
				middle: Math.round( ( r.top + r.bottom ) / 2 ), areaMiddle: Math.round( ( area.top + area.bottom ) / 2 ) };
		} );
		const box = await measure();
		check( `mode "${ mode }": the video fits in the window`, box && box.top >= 0 && box.left >= 0 && box.bottom <= box.vh && box.right <= box.vw, JSON.stringify( box ) );
		// In a narrow, tall window the width limits the video, so it must be centred vertically
		// (GLightbox's `display: block !important` once put it at the top).
		await page.setViewportSize( { width: 400, height: 900 } );
		await page.waitForTimeout( 600 );
		const narrow = await measure();
		check( `mode "${ mode }": the video is centred vertically`, narrow && narrow.bottom - narrow.top < narrow.vh * 0.85 && Math.abs( narrow.middle - narrow.areaMiddle ) <= 2, JSON.stringify( narrow ) );
		check( `mode "${ mode }": no JavaScript errors`, page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
		await context.close();
	}

	// iOS refuses play() with sound outside a tap. Simulate that: the video must then play muted,
	// and a later tap on a video (sound allowed again) must not stay muted.
	{
		setVideoMode( 'fopen' );
		const context = await browser.newContext();
		await context.addInitScript( () => {
			window.gfiRefuseSound = true;
			const play = HTMLMediaElement.prototype.play;
			HTMLMediaElement.prototype.play = function () {
				if ( window.gfiRefuseSound && ! this.muted ) {
					return Promise.reject( new DOMException( 'Refused in the test', 'NotAllowedError' ) );
				}
				return play.apply( this, arguments );
			};
		} );
		const page = await newPage( context );
		await page.goto( setup.pages.video_public.url );
		const playing = () => page.waitForFunction( () => {
			const video = document.querySelector( '.glightbox-container .gslide.current video' );
			return video && ! video.paused && video.currentTime > 0 && { muted: video.muted };
		}, null, { timeout: 15000 } ).then( ( h ) => h.jsonValue(), () => null );
		await page.click( '.immich-video-thumb' );
		const refused = await playing();
		check( 'sound refused (as on iOS): the video plays muted', refused && refused.muted, JSON.stringify( refused ) );
		await page.keyboard.press( 'Escape' );
		await page.waitForSelector( '.glightbox-container', { state: 'detached', timeout: 5000 } ).catch( () => {} );
		await page.evaluate( () => {
			window.gfiRefuseSound = false;
		} );
		await page.click( '.immich-video-thumb' );
		const allowed = await playing();
		check( 'a later tap plays with sound again', allowed && ! allowed.muted, JSON.stringify( allowed ) );
		check( 'no JavaScript errors with refused sound', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
		await context.close();
	}

	// Moving through an album: the video starts when an arrow key reaches its slide, and stops
	// when the lightbox moves on. (GLightbox's change events pass the old slide as slideNode.)
	if ( ! setup.pages.video_album ) {
		check( 'Immich has an album with a video and other items', false, 'none found; not tested' );
		return;
	}
	setVideoMode( 'fopen' );
	const context = await browser.newContext();
	const page = await newPage( context );
	await page.goto( setup.pages.video_album.url );
	const links = await page.$$( '.immich-album-grid a.immich-lightbox' );
	const isVideo = await page.evaluate( () => [ ...document.querySelectorAll( '.immich-album-grid a.immich-lightbox' ) ].map( ( a ) => a.classList.contains( 'immich-video-thumb' ) ) );
	const v = isVideo.indexOf( true );
	const from = v > 0 ? v - 1 : v + 1;
	const toward = v > 0 ? 'ArrowRight' : 'ArrowLeft';
	const away = v > 0 ? 'ArrowLeft' : 'ArrowRight';
	const videoState = () => page.evaluate( ( index ) => {
		const slide = document.querySelectorAll( '.glightbox-container .gslide' )[ index ];
		const video = slide && slide.querySelector( 'video' );
		return video ? { paused: video.paused, t: video.currentTime } : null;
	}, v );

	await links[ from ].click();
	await page.waitForSelector( '.glightbox-container .gslide.current', { timeout: 10000 } );
	await page.waitForTimeout( 1000 );
	await page.keyboard.press( toward );
	const arrived = await page.waitForFunction( ( index ) => {
		const slide = document.querySelectorAll( '.glightbox-container .gslide' )[ index ];
		const video = slide && slide.querySelector( 'video' );
		return video && ! video.paused && video.currentTime > 0;
	}, v, { timeout: 15000 } ).then( () => true, () => false );
	check( 'album: the video starts when an arrow key moves onto it', arrived, JSON.stringify( await videoState() ) );
	await page.keyboard.press( away );
	await page.waitForTimeout( 1500 );
	const left = await videoState();
	check( 'album: the video stops when the lightbox moves on', left && left.paused, JSON.stringify( left ) );

	// Moving on before the slide animation has finished: GLightbox's late slide_changed for the
	// video's slide must not start it again.
	await page.keyboard.press( toward );
	await page.waitForTimeout( 200 );
	await page.keyboard.press( away );
	await page.waitForTimeout( 2000 );
	const quick = await videoState();
	check( 'album: moving on quickly leaves the video stopped', quick && quick.paused, JSON.stringify( quick ) );

	// From one video to the next: all slides play through one shared <video> element (iOS lifts
	// its tap rule per element), which moves along and plays the next video.
	const second = isVideo.indexOf( true, v + 1 );
	if ( second > v ) {
		const page2 = await newPage( context );
		await page2.goto( setup.pages.video_album.url );
		await ( await page2.$$( '.immich-album-grid a.immich-lightbox' ) )[ v ].click();
		await page2.waitForSelector( '.glightbox-container .gslide.current video', { timeout: 10000 } ).catch( () => {} );
		await page2.waitForTimeout( 1000 );
		for ( let i = v; i < second; i++ ) {
			await page2.keyboard.press( 'ArrowRight' );
			await page2.waitForTimeout( 700 );
		}
		const next = await page2.waitForFunction( ( index ) => {
			const videos = document.querySelectorAll( '.glightbox-container video.immich-shared-video' );
			const slide = document.querySelectorAll( '.glightbox-container .gslide' )[ index ];
			return videos.length === 1 && slide.contains( videos[ 0 ] ) && ! videos[ 0 ].paused && videos[ 0 ].currentTime > 0;
		}, second, { timeout: 15000 } ).then( () => true, () => false );
		check( 'album: the next video plays in the same, shared video element', next, await page2.evaluate( () => document.querySelectorAll( '.glightbox-container video.immich-shared-video' ).length + ' shared elements' ) );
		// A click on a player control leaves the focus on that control, and Chrome then keeps the
		// arrow keys from the page; they must still move through the album. The control sits at a
		// fixed place in the player of each engine: Chrome's sound button, and WebKit's play
		// button (its sound button is not in the bar at this width). The click hit it when the
		// player's state changed.
		const current = () => page2.evaluate( () => [ ...document.querySelectorAll( '.glightbox-container .gslide' ) ].findIndex( ( s ) => s.classList.contains( 'current' ) ) );
		const control = engine === 'WebKit'
			? { x: ( b ) => b.x + 63, fromBottom: 20, state: 'paused', name: 'play button' }
			: { x: ( b ) => b.x + b.width - 120, fromBottom: 48, state: 'muted', name: 'sound button' };
		const playerState = () => page2.evaluate( ( prop ) => document.querySelector( 'video.immich-shared-video' )[ prop ], control.state );
		const box = await ( await page2.$( '.glightbox-container .gslide.current video.immich-shared-video' ) ).boundingBox();
		await page2.mouse.move( box.x + box.width / 2, box.y + box.height - control.fromBottom );
		await page2.waitForTimeout( 500 );
		const stateBefore = await playerState();
		await page2.mouse.click( control.x( box ), box.y + box.height - control.fromBottom );
		await page2.waitForTimeout( 500 );
		const clicked = ( await playerState() ) !== stateBefore;
		const before = await current();
		await page2.keyboard.press( 'ArrowLeft' );
		await page2.waitForTimeout( 1000 );
		const after = await current();
		check( `album: the arrow keys still move on after a click on the ${ control.name }`, clicked && after === before - 1, clicked ? `slide ${ before } → ${ after }, focus on ${ await page2.evaluate( () => document.activeElement && document.activeElement.nodeName ) }` : `the click did not hit the ${ control.name } (player layout changed?)` );
		check( 'album: no JavaScript errors moving from video to video', page2.jsErrors.length === 0, page2.jsErrors.join( '; ' ) );
	}
	check( 'album: no JavaScript errors', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
	await context.close();
}

async function livePhotoTests( browser, setup, check, setSection, setVideoMode ) {
	setSection( 'Browser: Live Photo' );
	if ( ! setup.pages.live_photo ) {
		check( 'Immich has a Live Photo to test with', false, 'no Live Photo found; not tested' );
		return;
	}

	for ( const mode of [ 'fopen', 'shared' ] ) {
		setVideoMode( mode );
		const context = await browser.newContext();
		const page = await newPage( context );
		await page.goto( setup.pages.live_photo.url );
		await page.click( '.immich-single-photo .immich-lightbox' );
		const button = await page.waitForSelector( '.glightbox-container .immich-live-btn', { timeout: 10000 } ).then( () => true, () => false );
		check( `mode "${ mode }": the lightbox shows the Live button`, button );
		if ( button ) {
			await page.click( '.glightbox-container .immich-live-btn' );
			const plays = await page.waitForFunction( () => {
				const video = document.querySelector( '.immich-live-video' );
				return video && ! video.paused && video.currentTime > 0;
			}, null, { timeout: 15000 } ).then( () => true, () => false );
			check( `mode "${ mode }": clicking it plays the motion part`, plays );
		}
		check( `mode "${ mode }": no JavaScript errors`, page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
		await context.close();
	}

	// A password-protected page: after entering the password, the lightbox shows the photo and the
	// Live button plays the motion part (both go through signed URLs bound to that page).
	setVideoMode( 'shared' );
	const context = await browser.newContext();
	const page = await newPage( context );
	await page.goto( setup.pages.live_password.url );
	await page.fill( 'input[name="post_password"]', setup.password );
	await Promise.all( [ page.waitForNavigation(), page.press( 'input[name="post_password"]', 'Enter' ) ] );
	const shown = await imageLoaded( page, '.immich-single-photo img' );
	check( 'password page: after the password the photo loads', shown );
	if ( shown ) {
		await page.click( '.immich-single-photo .immich-lightbox' );
		check( 'password page: the lightbox shows the photo', await imageLoaded( page, '.glightbox-container .gslide.current img' ) );
		const button = await page.waitForSelector( '.glightbox-container .immich-live-btn', { timeout: 10000 } ).then( () => true, () => false );
		if ( button ) {
			await page.click( '.glightbox-container .immich-live-btn' );
		}
		const plays = button && await page.waitForFunction( () => {
			const video = document.querySelector( '.immich-live-video' );
			return video && ! video.paused && video.currentTime > 0 && video.src.includes( 'gallery_for_immich_proxy=video' );
		}, null, { timeout: 15000 } ).then( () => true, () => false );
		check( 'password page: Live plays the motion part through WordPress', plays );
	}
	check( 'password page: no JavaScript errors', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
	await context.close();
}

async function settingsTests( browser, check, setSection, baseUrl ) {
	setSection( 'Browser: settings page' );
	const context = await browser.newContext();
	await logIn( context, baseUrl );
	const page = await newPage( context );
	const settingsUrl = `${ baseUrl }/wp-admin/options-general.php?page=gallery_for_immich`;
	await page.goto( settingsUrl );

	await page.click( '#gfi-test-btn' );
	const table = await page.waitForSelector( '#gfi-test-results table', { timeout: 30000 } ).then( () => true, () => false );
	const results = table ? await page.textContent( '#gfi-test-results' ) : '';
	check( 'the connection test shows its results', table );
	check( 'the connection test shows the Immich version', /v\d+\.\d+\.\d+/.test( results ), results.slice( 0, 200 ) );
	check( 'the connection test reports no missing permission', table && ! ( await page.$( '#gfi-test-results .notice-error' ) ), results.slice( 0, 200 ) );

	await page.fill( '#gfi-server-url', 'http://example.com' );
	await page.click( '#submit' );
	const modal = await page.waitForSelector( '#gfi-http-modal', { state: 'visible', timeout: 3000 } ).then( () => true, () => false );
	check( 'saving an http:// URL asks for confirmation', modal );
	await page.click( '#gfi-http-cancel' );
	check( 'Cancel closes the warning without saving', ! ( await page.isVisible( '#gfi-http-modal' ) ) && page.url() === settingsUrl, page.url() );

	// The key is never sent back to the browser; saving with the field left empty keeps it.
	await page.goto( settingsUrl );
	const keyField = await page.$eval( '#gfi-api-key', ( el ) => ( { value: el.value, placeholder: el.placeholder } ) );
	check( 'the API key field is empty and says the key is saved', keyField.value === '' && keyField.placeholder !== '', JSON.stringify( keyField ) );
	await page.click( '#submit' );
	await page.waitForSelector( '#setting-error-settings_updated', { timeout: 10000 } ).catch( () => {} );
	await page.click( '#gfi-test-btn' );
	await page.waitForSelector( '#gfi-test-results table', { timeout: 30000 } ).catch( () => {} );
	check( 'saving with an empty API key field keeps the key (the connection test still passes)', ! ( await page.$( '#gfi-test-results .notice-error' ) ) && /v\d+\.\d+\.\d+/.test( await page.textContent( '#gfi-test-results' ) ), ( await page.textContent( '#gfi-test-results' ) ).slice( 0, 200 ) );
	check( 'no JavaScript errors on the settings page', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );

	await context.close();
}

async function editorTests( browser, check, setSection, baseUrl ) {
	setSection( 'Browser: block editor' );
	const context = await browser.newContext();
	await logIn( context, baseUrl );
	const page = await newPage( context );
	const doubleRegistration = [];
	page.on( 'console', ( m ) => /gallery-for-immich\/gallery" is already registered/.test( m.text() ) && doubleRegistration.push( m.text() ) );
	await page.goto( `${ baseUrl }/wp-admin/post-new.php` );
	await page.waitForFunction( () => window.wp && wp.data && wp.blocks && wp.data.select( 'core/block-editor' ), null, { timeout: 30000 } );

	const registered = await page.evaluate( () => !! wp.blocks.getBlockType( 'gallery-for-immich/gallery' ) );
	check( 'the block is registered', registered );
	check( 'and registered once', doubleRegistration.length === 0, doubleRegistration.join( '; ' ) );
	if ( ! registered ) {
		await context.close();
		return;
	}

	await page.evaluate( () => {
		// Close the welcome guide, if shown, so it does not cover the sidebar.
		const prefs = wp.data.dispatch( 'core/preferences' );
		if ( prefs ) {
			prefs.set( 'core/edit-post', 'welcomeGuide', false );
		}
		const block = wp.blocks.createBlock( 'gallery-for-immich/gallery', { mode: 'single' } );
		wp.data.dispatch( 'core/block-editor' ).insertBlocks( block );
		wp.data.dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		( wp.data.dispatch( 'core/edit-post' ) || wp.data.dispatch( 'core/editor' ) ).openGeneralSidebar( 'edit-post/block' );
	} );

	check( 'the block has its own icon', await page.evaluate( () => {
		const blockIcon = wp.blocks.getBlockType( 'gallery-for-immich/gallery' ).icon;
		return !! ( blockIcon && blockIcon.src && blockIcon.src.type === 'svg' );
	} ) );
	// block.json carries a copy of the icon for WordPress.org; it must draw the same shapes.
	const iconShapes = await page.evaluate( async ( url ) => {
		const shapes = ( markup ) => [ ...new DOMParser().parseFromString( markup, 'image/svg+xml' ).querySelectorAll( 'rect' ) ]
			.map( ( el ) => [ 'x', 'y', 'width', 'height', 'rx', 'fill', 'stroke' ].map( ( a ) => el.getAttribute( a ) ).join( ' ' ) );
		const editor = wp.element.renderToString( wp.blocks.getBlockType( 'gallery-for-immich/gallery' ).icon.src );
		const json = ( await ( await fetch( url ) ).json() ).icon;
		return { editor: shapes( editor ), json: shapes( json ) };
	}, `${ baseUrl }/wp-content/plugins/gallery-for-immich/block.json` );
	check( 'block.json has the same icon as the editor', iconShapes.editor.length === 13 && JSON.stringify( iconShapes.editor ) === JSON.stringify( iconShapes.json ), JSON.stringify( iconShapes ).slice( 0, 300 ) );

	// The REST endpoint gives the date of each album's newest photo, for sorting.
	const restAlbums = await page.evaluate( () => wp.apiFetch( { path: '/gallery-for-immich/v1/albums' } ).then( ( d ) => d.albums ) );
	check( 'the album list carries endDate', restAlbums.length > 1 && restAlbums.some( ( a ) => a.endDate ), JSON.stringify( restAlbums[ 0 ] ) );

	// "Single album": a combobox that searches by name, newest albums first.
	const combo = page.locator( '.gallery-for-immich-album-picker input' );
	const comboReady = await combo.waitFor( { timeout: 30000 } ).then( () => true, () => false );
	check( 'the album picker is a searchable combobox', comboReady );
	if ( comboReady ) {
		await page.waitForFunction( () => ! /Loading/.test( document.querySelector( '.gallery-for-immich-album-picker' ).textContent ), null, { timeout: 30000 } ).catch( () => {} );
		await combo.click();
		const listed = await page.locator( '.gallery-for-immich-album-picker [role="option"]' ).allTextContents();
		const dates = listed.map( ( t ) => ( t.match( /\((\d{4}-\d{2}-\d{2})\)$/ ) || [] )[ 1 ] ).filter( Boolean );
		check( 'it lists the albums, newest first', listed.length > 1 && dates.length > 1 && dates.every( ( d, i ) => i === 0 || dates[ i - 1 ] >= d ), listed.slice( 0, 4 ).join( ' | ' ) );

		const target = restAlbums.filter( ( a ) => a.name.length > 3 ).pop();
		const term = target.name.slice( 0, Math.min( target.name.length, 8 ) );
		await combo.fill( term );
		const filtered = await page.locator( '.gallery-for-immich-album-picker [role="option"]' ).allTextContents();
		check( 'typing part of a name narrows the list', filtered.length >= 1 && filtered.length < listed.length && filtered.every( ( t ) => t.toLowerCase().includes( term.toLowerCase() ) ), `"${ term }": ${ filtered.slice( 0, 4 ).join( ' | ' ) }` );
		await page.locator( '.gallery-for-immich-album-picker [role="option"]' ).filter( { hasText: target.name } ).first().click();
		const chosen = await page.evaluate( () => {
			const block = wp.data.select( 'core/block-editor' ).getSelectedBlock();
			return block && block.attributes.album;
		} );
		const matching = restAlbums.filter( ( a ) => a.name === target.name ).map( ( a ) => a.id );
		check( 'choosing an album sets it in the block', matching.includes( chosen ), `${ chosen } for "${ target.name }"` );
	}

	// "Multiple albums": a search field above the checkboxes; checked albums move to the top.
	await page.evaluate( () => {
		const block = wp.data.select( 'core/block-editor' ).getSelectedBlock();
		wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( block.clientId, { mode: 'multiple', album: '' } );
	} );
	const list = page.locator( '.gallery-for-immich-album-list' );
	if ( await list.waitFor( { timeout: 10000 } ).then( () => true, () => false ) ) {
		const all = await list.locator( 'input[type="checkbox"]' ).count();
		const target = restAlbums[ restAlbums.length - 1 ];
		await page.getByRole( 'searchbox', { name: 'Search albums' } ).fill( target.name );
		const found = await list.locator( 'input[type="checkbox"]' ).count();
		check( 'the album search narrows the checkboxes', found >= 1 && found < all, `${ all } → ${ found }` );
		await list.locator( 'label' ).filter( { hasText: target.name } ).first().click();
		const picked = await page.evaluate( () => wp.data.select( 'core/block-editor' ).getSelectedBlock().attributes.albums );
		check( 'checking an album adds it', picked.length === 1, JSON.stringify( picked ) );
		check( 'and moves it out of the searched list', ( await list.locator( 'input[type="checkbox"]' ).count() ) === found - 1 );
	} else {
		check( 'the "Multiple albums" list appears', false );
	}

	// Blocks saved before 0.11 use the old names; the editor shows and writes the new ones.
	await page.evaluate( () => {
		wp.data.dispatch( 'core/block-editor' ).insertBlocks( [
			wp.blocks.createBlock( 'gallery-for-immich/gallery', { mode: 'asset', asset: 'a4138866-79fa-4e8a-af6a-1708463301b4', size: 600, show: [ 'gallery_name', 'asset_date' ] } ),
		] );
	} );
	const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
	await canvas.locator( '.wp-block-gallery-for-immich-gallery code', { hasText: 'asset=' } ).waitFor( { timeout: 10000 } ).catch( () => {} );
	const previews = await canvas.locator( '.wp-block-gallery-for-immich-gallery code' ).allTextContents().catch( () => [] );
	const oldBlock = previews.find( ( text ) => text.includes( 'asset=' ) ) || '';
	check( 'an old single-photo block shows width= instead of size=', oldBlock.includes( 'width="600"' ) && ! oldBlock.includes( 'size=' ), oldBlock || JSON.stringify( previews ) );
	check( 'an old block shows album_name instead of gallery_name', oldBlock.includes( 'show="album_name,asset_date"' ), oldBlock );

	check( 'no JavaScript errors in the block editor', page.jsErrors.length === 0, page.jsErrors.join( '; ' ) );
	await context.close();
}
