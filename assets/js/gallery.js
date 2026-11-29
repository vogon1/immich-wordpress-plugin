/**
 * Gallery for Immich: lightbox, video playback and Live Photos on the front end.
 *
 * Loaded only on pages with a gallery. Needs GLightbox, not jQuery. immichLivePhotoUrl and
 * immichNonce are set by the plugin just before this script.
 */
( function () {
	if ( typeof GLightbox !== 'function' ) {
		return;
	}

	var lightbox = GLightbox( {
		selector: '.immich-lightbox',
		touchNavigation: true,
		loop: false,
		zoomable: false,
		openEffect: 'zoom',
		closeEffect: 'fade',
		slideEffect: 'slide',
		type: 'image',
	} );

	// --- Video playback ---
	// Videos are inline content, which GLightbox does not play by itself. The video of a slide
	// starts when the slide is shown and stops when it is left.
	//
	// All slides play through one shared <video> element, which moves to the slide that is shown
	// and takes over the source of that slide's own video (rendered with preload="none" and
	// hidden). iOS only lets a video start with sound straight from a tap, and lifts that rule
	// per element once the viewer has started it: with one element, a video started by a tap
	// (or unmuted by the viewer) lets the next videos start by themselves, also when swiping.
	// Chrome on iOS does not even start a muted video without that.

	var sharedVideo = null;
	// Whether the muted fallback below muted the shared video, as opposed to the viewer.
	var mutedByFallback = false;

	function getSharedVideo() {
		if ( ! sharedVideo ) {
			sharedVideo = document.createElement( 'video' );
			// `nodrag` keeps GLightbox's slide dragging off the video, so the player's own seek
			// bar works (Safari otherwise drags the whole slide).
			sharedVideo.className = 'gvideo-local nodrag immich-shared-video';
			sharedVideo.controls = true;
			sharedVideo.playsInline = true;
			sharedVideo.setAttribute( 'playsinline', '' );
			sharedVideo.preload = 'auto';
			// GLightbox calls preventDefault() on every mouseup inside a slide, also when it is
			// not dragging. In Safari the seek bar then never sees the button being released and
			// keeps following the mouse. Stop the mouseup at the video, after its controls had it.
			sharedVideo.addEventListener( 'mouseup', function ( e ) {
				e.stopPropagation();
			} );
			// A click on a control (the sound button) leaves the focus on that control, and the
			// player then keeps the arrow keys and Escape to itself: Chrome does not even pass
			// them on to the page, nor the click, so GLightbox no longer moves on. Hand back
			// focus that came from the mouse; focus from the keyboard (Tab) stays.
			sharedVideo.addEventListener( 'focus', function () {
				setTimeout( function () {
					if ( document.activeElement === sharedVideo && ! sharedVideo.matches( ':focus-visible' ) ) {
						sharedVideo.blur();
					}
				}, 0 );
			} );
			// The viewer turned the sound on (or off) themselves: from now on that is their choice.
			sharedVideo.addEventListener( 'volumechange', function () {
				if ( ! sharedVideo.muted ) {
					mutedByFallback = false;
				}
			} );
		}
		return sharedVideo;
	}

	// The slide's own video, which only carries the source.
	function ownVideo( slideNode ) {
		return slideNode ? slideNode.querySelector( 'video.gvideo-local:not(.immich-shared-video)' ) : null;
	}

	function videoSource( video ) {
		var source = video.querySelector( 'source' );
		return ( source && source.getAttribute( 'src' ) ) || video.getAttribute( 'src' ) || '';
	}

	// Put the shared video in place of the slide's own video, with its source.
	function mountSharedVideo( slideNode ) {
		var own = ownVideo( slideNode );
		if ( ! own ) {
			return null;
		}
		var video = getSharedVideo();
		if ( video.nextSibling !== own ) {
			// Show the own video again where the shared one leaves, so that slide keeps its size.
			var left = video.parentNode && video.nextSibling;
			if ( left && left.classList && left.classList.contains( 'gvideo-local' ) ) {
				left.style.display = '';
			}
			own.parentNode.insertBefore( video, own );
		}
		own.style.display = 'none';
		var src = videoSource( own );
		if ( video.getAttribute( 'src' ) !== src ) {
			video.setAttribute( 'src', src );
		}
		return video;
	}

	function playVideo( slideNode ) {
		var video = mountSharedVideo( slideNode );
		if ( ! video || ! video.paused ) {
			return;
		}
		var promise = video.play();
		if ( promise && promise.catch ) {
			promise.catch( function () {
				// Playing with sound was refused: iOS only allows it straight from a tap. Play muted
				// instead; the viewer can turn the sound on in the player, which also lifts the rule
				// for the next videos. Not when the viewer has moved on in the meantime (then pause()
				// cut the play off).
				if ( ! video.muted && video.paused && activeSlide() && activeSlide().contains( video ) ) {
					video.muted = true;
					mutedByFallback = true;
					video.play().catch( function () {} );
				}
			} );
		}
	}

	// The slide that is shown now. GLightbox's slide_before_change and slide_changed events pass
	// the slide that is being left as slideNode, and slide_changed comes after the animation, so
	// when the viewer moves on quickly it arrives late, for a slide that is no longer shown.
	// lightbox.index is always the slide the viewer is on.
	function activeSlide() {
		var slides = document.querySelectorAll( '.glightbox-container .gslide' );
		return slides[ lightbox.index ] || null;
	}

	// Stop the shared video when it is on another slide than the given one.
	function stopOtherVideos( keep ) {
		var video = sharedVideo;
		if ( video && ! video.paused && ! ( keep && keep.contains( video ) ) ) {
			video.pause();
			video.currentTime = 0;
		}
	}

	// Fired while the swipe, arrow key or click is still being handled, so iOS still counts the
	// play() as started by the viewer. The slide's video exists already when GLightbox preloaded it.
	lightbox.on( 'slide_before_change', function () {
		var next = activeSlide();
		stopOtherVideos( next );
		playVideo( next );
	} );

	// After the slide animation: for a video that was not loaded yet when the slide changed.
	lightbox.on( 'slide_changed', function () {
		var current = activeSlide();
		stopOtherVideos( current );
		playVideo( current );
		checkForLivePhoto();
	} );

	// The video of the slide that opened the lightbox.
	lightbox.on( 'slide_after_load', function ( data ) {
		var node = ( data && data.slideNode ) || null;
		if ( node && node === activeSlide() && ownVideo( node ) ) {
			playVideo( node );
		}
	} );

	lightbox.on( 'close', function () {
		if ( sharedVideo ) {
			sharedVideo.pause();
		}
	} );

	// Opening the lightbox is a tap or click, which may play with sound again: undo a mute that
	// only the fallback set, during an earlier visit to the lightbox.
	document.addEventListener( 'click', function ( e ) {
		if ( sharedVideo && mutedByFallback && e.target.closest && e.target.closest( '.immich-lightbox' ) ) {
			sharedVideo.muted = false;
			mutedByFallback = false;
		}
	}, true );

	// --- Live Photo support ---
	// Build a map of preview-URL asset-id → live-photo-video-id from anchor tags
	var livePhotoMap = {};
	document.querySelectorAll( '.immich-lightbox[data-live-photo-id]' ).forEach( function ( el ) {
		var match = el.href && el.href.match( /id=([a-f0-9-]{36})/i );
		if ( match ) {
			livePhotoMap[ match[ 1 ] ] = {
				id: el.getAttribute( 'data-live-photo-id' ),
				sig: el.getAttribute( 'data-live-photo-sig' ),
				post: el.getAttribute( 'data-live-photo-post' ) || '0',
			};
		}
	} );

	function removeLivePhotoUI() {
		var btn = document.querySelector( '.immich-live-btn' );
		if ( btn ) btn.remove();
		var vid = document.querySelector( '.immich-live-video' );
		if ( vid ) {
			vid.pause();
			vid.src = '';
			vid.remove();
		}
		var hiddenImg = document.querySelector( '.gslide.current .gslide-media img[style*="visibility"]' );
		if ( hiddenImg ) hiddenImg.style.visibility = '';
	}

	function checkForLivePhoto() {
		removeLivePhotoUI();
		setTimeout( function () {
			var slide = document.querySelector( '.gslide.current .gslide-media' );
			if ( ! slide ) return;
			var img = slide.querySelector( 'img' );
			if ( ! img ) return;
			var match = img.src.match( /id=([a-f0-9-]{36})/i );
			if ( ! match ) return;
			var liveId = livePhotoMap[ match[ 1 ] ];
			if ( ! liveId ) return;

			var btn = document.createElement( 'button' );
			btn.className = 'immich-live-btn';
			btn.setAttribute( 'aria-label', 'Play live photo' );
			btn.innerHTML = 'Live';
			slide.style.position = 'relative';
			slide.appendChild( btn );

			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				e.stopPropagation();
				btn.disabled = true;
				btn.innerHTML = '&#8230;';
				fetch( immichLivePhotoUrl + ( immichLivePhotoUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + 'asset_id=' + encodeURIComponent( liveId.id ) + '&sig=' + encodeURIComponent( liveId.sig ) + '&post=' + encodeURIComponent( liveId.post ), {
					headers: { 'X-WP-Nonce': immichNonce },
				} )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( data ) {
						if ( ! data.url ) {
							btn.disabled = false;
							btn.innerHTML = 'Live';
							return;
						}
						img.style.visibility = 'hidden';
						btn.style.display = 'none';
						var video = document.createElement( 'video' );
						video.className = 'immich-live-video';
						video.src = data.url;
						video.autoplay = true;
						video.loop = true;
						video.playsInline = true;
						video.controls = false;
						video.style.cssText = 'position:absolute;top:0;left:0;width:100%;height:100%;object-fit:contain;display:block;';
						slide.appendChild( video );
						video.play().catch( function () {} );
					} )
					.catch( function () {
						btn.disabled = false;
						btn.innerHTML = 'Live';
					} );
			} );
		}, 350 );
	}

	lightbox.on( 'open', function () {
		checkForLivePhoto();
	} );
} )();
