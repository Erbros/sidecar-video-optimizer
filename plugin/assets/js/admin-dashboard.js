( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	var config = window.svoptDashboardConfig || {
		pollActiveMs: 4000,
		pollIdleMs: 10000,
	};

	function byId( id ) {
		return document.getElementById( id );
	}

	function setText( id, text ) {
		var el = byId( id );
		if ( el ) {
			el.textContent = text;
		}
	}

	function statusLabel( status ) {
		switch ( status ) {
			case 'transcoded':
				return __( 'Optimized', 'sidecar-video-optimizer' );
			case 'fast_path':
				return __( 'Already Optimal', 'sidecar-video-optimizer' );
			case 'pending':
				return __( 'Awaiting Sidecar', 'sidecar-video-optimizer' );
			default:
				return __( 'Not Yet Processed', 'sidecar-video-optimizer' );
		}
	}

	function stateLabel( state ) {
		switch ( state ) {
			case 'processing':
				return __( 'Processing', 'sidecar-video-optimizer' );
			case 'scanning':
				return __( 'Scanning', 'sidecar-video-optimizer' );
			case 'paused':
				return __( 'Paused', 'sidecar-video-optimizer' );
			case 'idle':
				return __( 'Idle', 'sidecar-video-optimizer' );
			default:
				return __( 'Offline', 'sidecar-video-optimizer' );
		}
	}

	function formatElapsed( seconds ) {
		var secs = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );
		if ( secs < 60 ) {
			/* translators: %d: elapsed seconds */
			return sprintf( __( '%ds', 'sidecar-video-optimizer' ), secs );
		}
		if ( secs < 3600 ) {
			/* translators: %d: elapsed minutes */
			return sprintf( __( '%dm', 'sidecar-video-optimizer' ), Math.floor( secs / 60 ) );
		}
		if ( secs < 86400 ) {
			/* translators: %d: elapsed hours */
			return sprintf( __( '%dh', 'sidecar-video-optimizer' ), Math.floor( secs / 3600 ) );
		}
		/* translators: %d: elapsed days */
		return sprintf( __( '%dd', 'sidecar-video-optimizer' ), Math.floor( secs / 86400 ) );
	}

	function renderBanner( sidecar ) {
		var banner = byId( 'svopt-live-banner' );
		if ( ! banner || ! sidecar ) {
			return;
		}

		var state = sidecar.state || 'offline';
		banner.className = 'svopt-live-banner svopt-state-' + state;

		var encoder = sidecar.vaapi_available
			? __( 'Intel VAAPI', 'sidecar-video-optimizer' )
			: __( 'CPU libx264', 'sidecar-video-optimizer' );
		setText( 'svopt-encoder-badge', encoder );

		var headline;
		if ( state === 'processing' ) {
			headline = sidecar.current_file
				? sprintf(
						/* translators: %s: relative file path */
						__( 'Sidecar Working — Processing %s', 'sidecar-video-optimizer' ),
						sidecar.current_file
				  )
				: __( 'Sidecar Working — Transcoding video…', 'sidecar-video-optimizer' );
		} else if ( state === 'scanning' ) {
			headline = __( 'Sidecar Scanning /uploads for unprocessed videos…', 'sidecar-video-optimizer' );
		} else if ( state === 'paused' ) {
			headline = __( 'Sidecar Paused (Processing disabled in settings)', 'sidecar-video-optimizer' );
		} else if ( state === 'idle' ) {
			headline = __( 'Sidecar Online — Watching /uploads for new videos', 'sidecar-video-optimizer' );
		} else {
			headline = __( 'Sidecar Offline — Not responding', 'sidecar-video-optimizer' );
		}
		setText( 'svopt-status-headline', headline );

		var subline;
		if ( state !== 'offline' ) {
			subline = __( 'Connected to sidecar container', 'sidecar-video-optimizer' );
		} else if ( typeof sidecar.heartbeat_age === 'number' ) {
			subline = sprintf(
				/* translators: %s: elapsed time since sidecar was last seen */
				__( 'Last seen %s ago — ensure the sidecar container is running and sharing /uploads.', 'sidecar-video-optimizer' ),
				formatElapsed( sidecar.heartbeat_age )
			);
		} else {
			subline = __(
				'Ensure the sidecar container is running and sharing the /uploads volume.',
				'sidecar-video-optimizer'
			);
		}
		if ( sidecar.scan_requested && state !== 'scanning' ) {
			subline += ' · ' + __( 'Scan queued…', 'sidecar-video-optimizer' );
		}
		setText( 'svopt-status-subline', subline );

		var errBox = byId( 'svopt-last-error' );
		if ( errBox ) {
			var errP = errBox.querySelector( 'p' );
			if ( sidecar.last_error ) {
				if ( errP ) {
					errP.textContent = sidecar.last_error;
				}
				errBox.hidden = false;
			} else {
				if ( errP ) {
					errP.textContent = '';
				}
				errBox.hidden = true;
			}
		}

		setText(
			'svopt-row-sidecar',
			stateLabel( state ) + ' · ' + encoder
		);

		var activity = __( 'Idle', 'sidecar-video-optimizer' );
		if ( state === 'processing' && sidecar.current_file ) {
			activity =
				sidecar.current_file +
				( sidecar.current_codec ? ' (' + sidecar.current_codec + ')' : '' );
		} else if ( sidecar.last_completed_file ) {
			activity = sprintf(
				/* translators: %s: last completed video path */
				__( 'Last completed: %s', 'sidecar-video-optimizer' ),
				sidecar.last_completed_file
			);
		}
		setText( 'svopt-row-activity', activity );
	}

	function renderKpis( stats ) {
		if ( ! stats ) {
			return;
		}

		setText( 'svopt-kpi-transcoded', String( stats.transcoded_count || 0 ) );
		setText( 'svopt-kpi-fastpath', String( stats.fast_path_count || 0 ) );
		setText( 'svopt-kpi-unprocessed', String( stats.unprocessed_count || 0 ) );
		setText(
			'svopt-kpi-unprocessed-sub',
			sprintf(
				/* translators: 1: pending newly uploaded count, 2: older untracked count */
				__( '%1$d newly uploaded · %2$d older untracked', 'sidecar-video-optimizer' ),
				stats.pending_count || 0,
				stats.untracked_count || 0
			)
		);

		if ( ( stats.total_orig_bytes || 0 ) > 0 ) {
			var pct = Number( stats.saved_percent || 0 );
			var pctText = ( stats.total_saved_bytes || 0 ) < 0
				? '+' + Math.abs( pct ).toFixed( 1 ) + '%'
				: pct.toFixed( 1 ) + '%';
			setText( 'svopt-kpi-saved', ( stats.total_saved_formatted || '0 B' ) + ' (' + pctText + ')' );
			setText(
				'svopt-kpi-saved-sub',
				( stats.total_orig_formatted || '0 B' ) + ' -> ' + ( stats.total_opt_formatted || '0 B' )
			);
		} else {
			setText( 'svopt-kpi-saved', '0 B' );
			setText( 'svopt-kpi-saved-sub', __( 'Calculated after first optimized video', 'sidecar-video-optimizer' ) );
		}

		setText( 'svopt-row-sync-queue', String( stats.sync_queue_count || 0 ) );
	}

	function renderSystemRows( system ) {
		if ( ! system ) {
			return;
		}

		var uploadsTd = byId( 'svopt-row-uploads' );
		if ( uploadsTd ) {
			uploadsTd.textContent = '';
			var uploadsCode = document.createElement( 'code' );
			uploadsCode.textContent = system.uploads_dir || '';
			uploadsTd.appendChild( uploadsCode );
			uploadsTd.appendChild(
				document.createTextNode(
					' (' +
						( system.uploads_writable
							? __( 'Writable', 'sidecar-video-optimizer' )
							: __( 'Not Writable', 'sidecar-video-optimizer' ) ) +
						')'
				)
			);
		}

		var configTd = byId( 'svopt-row-config' );
		if ( configTd ) {
			configTd.textContent = '';
			var configCode = document.createElement( 'code' );
			configCode.textContent = system.config_file || '';
			configTd.appendChild( configCode );
			configTd.appendChild(
				document.createTextNode(
					' — ' +
						( system.config_present
							? __( 'Present', 'sidecar-video-optimizer' )
							: __( 'Missing (save settings to generate)', 'sidecar-video-optimizer' ) )
				)
			);
		}

		setText( 'svopt-row-last-sync', system.last_sync_text || '' );
	}

	function renderRecent( items ) {
		var tbody = byId( 'svopt-recent-tbody' );
		if ( ! tbody ) {
			return;
		}

		tbody.textContent = '';

		if ( ! Array.isArray( items ) || items.length === 0 ) {
			var emptyTr = document.createElement( 'tr' );
			var emptyTd = document.createElement( 'td' );
			emptyTd.colSpan = 5;
			emptyTd.textContent = __( 'No videos uploaded yet.', 'sidecar-video-optimizer' );
			emptyTr.appendChild( emptyTd );
			tbody.appendChild( emptyTr );
			return;
		}

		items.forEach( function ( item ) {
			var tr = document.createElement( 'tr' );

			var titleTd = document.createElement( 'td' );
			var link = document.createElement( 'a' );
			link.href = item.edit_url || '#';
			link.textContent = item.title || '#' + item.id;
			titleTd.appendChild( link );
			tr.appendChild( titleTd );

			var statusTd = document.createElement( 'td' );
			var badge = document.createElement( 'span' );
			var st = item.status || 'untracked';
			badge.className = 'svopt-badge svopt-badge-' + st;
			badge.textContent = statusLabel( st );
			statusTd.appendChild( badge );
			tr.appendChild( statusTd );

			var codecTd = document.createElement( 'td' );
			if ( item.source_codec && item.codec ) {
				codecTd.textContent = item.source_codec + ' -> ' + item.codec;
			} else {
				codecTd.textContent = item.codec || '—';
			}
			tr.appendChild( codecTd );

			var sizeTd = document.createElement( 'td' );
			if ( ( item.orig_bytes || 0 ) > 0 && ( item.opt_bytes || 0 ) > 0 ) {
				sizeTd.textContent = item.orig_formatted + ' -> ' + item.opt_formatted;
			} else if ( ( item.opt_bytes || 0 ) > 0 ) {
				sizeTd.textContent = item.opt_formatted;
			} else {
				sizeTd.textContent = '—';
			}
			tr.appendChild( sizeTd );

			var savedTd = document.createElement( 'td' );
			if ( ( item.saved_bytes || 0 ) > 0 ) {
				savedTd.textContent = item.saved_formatted;
			} else if ( ( item.saved_bytes || 0 ) < 0 ) {
				var incSpan = document.createElement( 'span' );
				incSpan.className = 'svopt-size-increase';
				incSpan.textContent = item.saved_formatted;
				savedTd.appendChild( incSpan );
			} else {
				savedTd.textContent = '—';
			}
			tr.appendChild( savedTd );

			tbody.appendChild( tr );
		} );
	}

	function initBitrateControls() {
		var inputs = document.querySelectorAll( '.svopt-mbps-input' );
		if ( ! inputs || inputs.length === 0 ) {
			return;
		}

		var audioSelect = byId( 'svopt_audio_bitrate' );

		function getAudioKbps() {
			if ( ! audioSelect ) {
				return 128;
			}
			var parsed = parseInt( String( audioSelect.value || '128' ).replace( /[^0-9]/g, '' ), 10 );
			return parsed > 0 ? parsed : 128;
		}

		function updateEstimate( input ) {
			var targetId = input.getAttribute( 'data-svopt-estimate-target' );
			if ( ! targetId ) {
				return;
			}
			var minVal = parseFloat( input.min );
			var maxVal = parseFloat( input.max );
			var raw = parseFloat( String( input.value ).replace( ',', '.' ) );
			if ( isNaN( raw ) ) {
				return;
			}
			var clamped = raw;
			if ( ! isNaN( minVal ) ) {
				clamped = Math.max( minVal, clamped );
			}
			if ( ! isNaN( maxVal ) ) {
				clamped = Math.min( maxVal, clamped );
			}

			var audioKbps = getAudioKbps();
			var estMb = ( ( clamped * 1000 + audioKbps ) * 60 ) / 8000;
			setText(
				targetId,
				sprintf(
					/* translators: 1: estimated size in MB, 2: audio bitrate in kbps */
					__( 'Est. max ~%1$s MB / 1 min video (incl. %2$d kbps audio)', 'sidecar-video-optimizer' ),
					estMb.toFixed( 1 ),
					audioKbps
				)
			);
		}

		Array.prototype.forEach.call( inputs, function ( input ) {
			updateEstimate( input );
			input.addEventListener( 'input', function () {
				updateEstimate( input );
			} );
			input.addEventListener( 'change', function () {
				updateEstimate( input );
			} );
		} );

		var stepButtons = document.querySelectorAll( '.svopt-step-btn' );
		Array.prototype.forEach.call( stepButtons, function ( btn ) {
			btn.addEventListener( 'click', function () {
				var inputId = btn.getAttribute( 'data-svopt-target' );
				var stepDelta = parseFloat( btn.getAttribute( 'data-svopt-step' ) || '0' );
				var input = inputId ? byId( inputId ) : null;
				if ( ! input || isNaN( stepDelta ) ) {
					return;
				}
				var minVal = parseFloat( input.min );
				var maxVal = parseFloat( input.max );
				var current = parseFloat( String( input.value ).replace( ',', '.' ) );
				if ( isNaN( current ) ) {
					current = ! isNaN( minVal ) ? minVal : 6.0;
				}
				var next = Math.round( ( current + stepDelta ) * 10 ) / 10;
				if ( ! isNaN( minVal ) ) {
					next = Math.max( minVal, next );
				}
				if ( ! isNaN( maxVal ) ) {
					next = Math.min( maxVal, next );
				}
				input.value = next.toFixed( 1 );
				updateEstimate( input );
			} );
		} );

		if ( audioSelect ) {
			audioSelect.addEventListener( 'change', function () {
				Array.prototype.forEach.call( inputs, updateEstimate );
			} );
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initBitrateControls();

		if ( ! byId( 'svopt-live-banner' ) ) {
			return;
		}

		var timerId = null;

		function clearTimer() {
			if ( timerId !== null ) {
				window.clearTimeout( timerId );
				timerId = null;
			}
		}

		function nextDelay( data ) {
			var state = data && data.sidecar ? data.sidecar.state : 'offline';
			var pending = data && data.stats ? ( data.stats.pending_count || 0 ) + ( data.stats.sync_queue_count || 0 ) : 0;
			var scanRequested = data && data.sidecar ? !! data.sidecar.scan_requested : false;
			if ( state === 'processing' || state === 'scanning' || pending > 0 || scanRequested ) {
				return config.pollActiveMs || 4000;
			}
			return config.pollIdleMs || 10000;
		}

		function schedule( delayMs ) {
			clearTimer();
			if ( document.hidden ) {
				return;
			}
			timerId = window.setTimeout( refreshDashboard, delayMs );
		}

		function refreshDashboard() {
			apiFetch( { path: '/sidecar-video-optimizer/v1/dashboard' } )
				.then( function ( data ) {
					if ( ! data ) {
						schedule( config.pollIdleMs || 10000 );
						return;
					}
					renderBanner( data.sidecar );
					renderKpis( data.stats );
					renderSystemRows( data.system );
					renderRecent( data.recent_videos );
					setText( 'svopt-live-indicator', __( 'Live auto-refresh active', 'sidecar-video-optimizer' ) );
					schedule( nextDelay( data ) );
				} )
				.catch( function () {
					setText( 'svopt-live-indicator', __( 'Auto-refresh retrying…', 'sidecar-video-optimizer' ) );
					schedule( config.pollIdleMs || 10000 );
				} );
		}

		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				clearTimer();
			} else {
				refreshDashboard();
			}
		} );

		schedule( config.pollActiveMs || 4000 );
	} );
} )( window.wp );
