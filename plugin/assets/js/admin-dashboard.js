( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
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

	function safeAdminUrl( url ) {
		if ( typeof url === 'string' && /^(https?:\/\/|\/)/i.test( url ) ) {
			return url;
		}
		return '#';
	}

	function sanitizeClassToken( token, fallback ) {
		if ( typeof token === 'string' && /^[a-z0-9_-]+$/i.test( token ) ) {
			return token;
		}
		return fallback;
	}

	function statusLabel( status, context ) {
		switch ( status ) {
			case 'transcoded':
				return __( 'Optimized', 'sidecar-video-optimizer' );
			case 'fast_path':
				return context === 'media'
					? __( 'Already optimal', 'sidecar-video-optimizer' )
					: __( 'Already Optimal', 'sidecar-video-optimizer' );
			case 'deduplicated':
				return __( 'Deduplicated', 'sidecar-video-optimizer' );
			case 'pending':
				return context === 'media'
					? __( 'Pending', 'sidecar-video-optimizer' )
					: __( 'Awaiting Sidecar', 'sidecar-video-optimizer' );
			case 'failed':
				return __( 'Failed', 'sidecar-video-optimizer' );
			default:
				return context === 'media'
					? __( 'Not optimized', 'sidecar-video-optimizer' )
					: __( 'Not Yet Processed', 'sidecar-video-optimizer' );
		}
	}

	var openConfirmState = null;

	function hasOptimizeAck() {
		try {
			return window.sessionStorage.getItem( 'svopt_optimize_ack' ) === '1';
		} catch ( e ) {
			return false;
		}
	}

	function setOptimizeAck() {
		try {
			window.sessionStorage.setItem( 'svopt_optimize_ack', '1' );
		} catch ( e ) {
			// Ignore storage restrictions.
		}
	}

	function clearInlineConfirms( exceptCell ) {
		var openBoxes = document.querySelectorAll( '.svopt-inline-confirm' );
		Array.prototype.forEach.call( openBoxes, function ( box ) {
			var parentCell = box.closest ? box.closest( '.svopt-status-cell' ) : box.parentNode;
			if ( exceptCell && parentCell === exceptCell ) {
				return;
			}
			box.parentNode.removeChild( box );
			if ( parentCell ) {
				var clickable = parentCell.querySelector( '.svopt-badge-clickable' );
				if ( clickable ) {
					clickable.setAttribute( 'aria-expanded', 'false' );
				}
			}
		} );
	}

	function renderInlineConfirm( cell, mode ) {
		clearInlineConfirms( cell );
		var existing = cell.querySelector( '.svopt-inline-confirm' );
		if ( existing ) {
			existing.parentNode.removeChild( existing );
		}

		var ext = String( cell.getAttribute( 'data-svopt-ext' ) || '' ).toLowerCase();
		var videoId = Number( cell.getAttribute( 'data-svopt-video-id' ) || 0 );
		openConfirmState = { videoId: videoId, mode: mode };

		var box = document.createElement( 'div' );
		box.className = 'svopt-inline-confirm';

		var msg = document.createElement( 'div' );
		msg.className = 'svopt-inline-confirm-text';
		if ( mode === 'recheck' ) {
			msg.textContent = __(
				'Re-check against current settings? Only re-processes if this video exceeds your current resolution, bitrate, frame-rate, or audio settings.',
				'sidecar-video-optimizer'
			);
		} else if ( ext && ext !== 'mp4' ) {
			msg.textContent = sprintf(
				/* translators: %s: source file extension */
				__( 'Converts .%s to a web-optimized H.264 MP4 and replaces the original file in the background.', 'sidecar-video-optimizer' ),
				ext
			);
		} else {
			msg.textContent = __(
				'Replaces the original file with a web-optimized H.264 MP4 in the background.',
				'sidecar-video-optimizer'
			);
		}
		box.appendChild( msg );

		var actions = document.createElement( 'div' );
		actions.className = 'svopt-inline-confirm-actions';

		var confirmBtn = document.createElement( 'button' );
		confirmBtn.type = 'button';
		if ( mode === 'recheck' ) {
			confirmBtn.className = 'button button-secondary button-small';
			confirmBtn.setAttribute( 'data-svopt-action', 'confirm-recheck' );
			confirmBtn.textContent = __( 'Force Re-check', 'sidecar-video-optimizer' );
		} else {
			confirmBtn.className = 'button button-primary button-small';
			confirmBtn.setAttribute( 'data-svopt-action', 'confirm-optimize' );
			confirmBtn.textContent = __( 'Confirm', 'sidecar-video-optimizer' );
		}
		actions.appendChild( confirmBtn );

		var cancelBtn = document.createElement( 'button' );
		cancelBtn.type = 'button';
		cancelBtn.className = 'button-link svopt-inline-cancel';
		cancelBtn.setAttribute( 'data-svopt-action', 'cancel-confirm' );
		cancelBtn.textContent = __( 'Cancel', 'sidecar-video-optimizer' );
		actions.appendChild( cancelBtn );

		box.appendChild( actions );
		cell.appendChild( box );

		var clickable = cell.querySelector( '.svopt-badge-clickable' );
		if ( clickable ) {
			clickable.setAttribute( 'aria-expanded', 'true' );
		}
	}

	function populateStatusCell( cell, opts ) {
		var st = sanitizeClassToken( opts.status || 'untracked', 'untracked' );
		var context = opts.context === 'media' ? 'media' : 'settings';
		var ext = String( opts.ext || '' ).toLowerCase();
		var videoId = Number( opts.id || 0 );

		cell.className = 'svopt-status-cell';
		cell.setAttribute( 'data-svopt-video-id', String( videoId ) );
		cell.setAttribute( 'data-svopt-status', st );
		cell.setAttribute( 'data-svopt-ext', ext );
		cell.setAttribute( 'data-svopt-context', context );
		cell.textContent = '';

		var line = document.createElement( 'div' );
		line.className = 'svopt-status-line';

		if ( st === 'transcoded' || st === 'fast_path' || st === 'deduplicated' ) {
			var badgeBtn = document.createElement( 'button' );
			badgeBtn.type = 'button';
			badgeBtn.className = 'svopt-badge svopt-badge-' + st + ' svopt-badge-clickable';
			badgeBtn.setAttribute( 'data-svopt-action', 'prompt-recheck' );
			badgeBtn.title = __( 'Click to force re-check against current settings', 'sidecar-video-optimizer' );
			badgeBtn.setAttribute( 'aria-expanded', 'false' );
			badgeBtn.textContent = statusLabel( st, context );
			line.appendChild( badgeBtn );
		} else {
			var badgeSpan = document.createElement( 'span' );
			badgeSpan.className = 'svopt-badge svopt-badge-' + st;
			badgeSpan.textContent = statusLabel( st, context );
			line.appendChild( badgeSpan );

			if ( st === 'untracked' ) {
				var optBtn = document.createElement( 'button' );
				optBtn.type = 'button';
				optBtn.className = 'button button-small svopt-inline-action-btn';
				optBtn.setAttribute( 'data-svopt-action', 'optimize' );
				optBtn.textContent = __( 'Optimize', 'sidecar-video-optimizer' );
				line.appendChild( optBtn );
			} else if ( st === 'failed' ) {
				var retryBtn = document.createElement( 'button' );
				retryBtn.type = 'button';
				retryBtn.className = 'button button-small svopt-inline-action-btn';
				retryBtn.setAttribute( 'data-svopt-action', 'retry' );
				retryBtn.textContent = __( 'Retry', 'sidecar-video-optimizer' );
				line.appendChild( retryBtn );
			}
		}

		cell.appendChild( line );

		if ( st === 'failed' && opts.lastError ) {
			var errDiv = document.createElement( 'div' );
			errDiv.className = 'svopt-media-error';
			errDiv.textContent = opts.lastError;
			cell.appendChild( errDiv );
		} else if ( opts.offlineQueued ) {
			var offlineDiv = document.createElement( 'div' );
			offlineDiv.className = 'svopt-offline-note';
			offlineDiv.textContent = __( 'Queued — waiting for container', 'sidecar-video-optimizer' );
			cell.appendChild( offlineDiv );
		}

		if (
			openConfirmState &&
			openConfirmState.videoId === videoId &&
			( ( openConfirmState.mode === 'optimize' && st === 'untracked' ) ||
				( openConfirmState.mode === 'recheck' &&
					( st === 'transcoded' || st === 'fast_path' || st === 'deduplicated' ) ) )
		) {
			renderInlineConfirm( cell, openConfirmState.mode );
		}
	}

	function initVideoActionControls( onAfterQueue ) {
		document.addEventListener( 'click', function ( evt ) {
			var targetEl = evt.target && evt.target.nodeType === 3 ? evt.target.parentElement : evt.target;
			var actionBtn = targetEl && targetEl.closest ? targetEl.closest( '[data-svopt-action]' ) : null;
			if ( ! actionBtn ) {
				return;
			}
			var cell = actionBtn.closest( '.svopt-status-cell' );
			if ( ! cell ) {
				return;
			}

			evt.preventDefault();

			var action = actionBtn.getAttribute( 'data-svopt-action' );
			var videoId = Number( cell.getAttribute( 'data-svopt-video-id' ) || 0 );
			var ext = String( cell.getAttribute( 'data-svopt-ext' ) || '' ).toLowerCase();
			var context = cell.getAttribute( 'data-svopt-context' ) || 'settings';

			if ( action === 'cancel-confirm' ) {
				openConfirmState = null;
				clearInlineConfirms( null );
				return;
			}

			if ( action === 'optimize' ) {
				if ( hasOptimizeAck() ) {
					openConfirmState = null;
					queueVideoRequest( cell, videoId, ext, context, false, onAfterQueue );
				} else if ( cell.querySelector( '.svopt-inline-confirm' ) ) {
					openConfirmState = null;
					clearInlineConfirms( null );
				} else {
					renderInlineConfirm( cell, 'optimize' );
				}
				return;
			}

			if ( action === 'confirm-optimize' ) {
				setOptimizeAck();
				openConfirmState = null;
				queueVideoRequest( cell, videoId, ext, context, false, onAfterQueue );
				return;
			}

			if ( action === 'retry' ) {
				openConfirmState = null;
				queueVideoRequest( cell, videoId, ext, context, false, onAfterQueue );
				return;
			}

			if ( action === 'prompt-recheck' ) {
				if ( cell.querySelector( '.svopt-inline-confirm' ) ) {
					openConfirmState = null;
					clearInlineConfirms( null );
				} else {
					renderInlineConfirm( cell, 'recheck' );
				}
				return;
			}

			if ( action === 'confirm-recheck' ) {
				openConfirmState = null;
				queueVideoRequest( cell, videoId, ext, context, true, onAfterQueue );
			}
		} );
	}

	function queueVideoRequest( cell, videoId, ext, context, forceRecheck, onAfterQueue ) {
		if ( ! videoId ) {
			return;
		}

		var buttons = cell.querySelectorAll( 'button' );
		Array.prototype.forEach.call( buttons, function ( b ) {
			b.disabled = true;
		} );

		var prevErr = cell.querySelector( '.svopt-media-error' );
		if ( prevErr ) {
			prevErr.parentNode.removeChild( prevErr );
		}

		apiFetch( {
			path: '/sidecar-video-optimizer/v1/optimize/' + encodeURIComponent( videoId ),
			method: 'POST',
			data: {
				force_recheck: !! forceRecheck,
			},
		} )
			.then( function ( resp ) {
				populateStatusCell( cell, {
					id: videoId,
					status: 'pending',
					ext: resp && resp.ext ? resp.ext : ext,
					context: context,
					offlineQueued: resp && resp.sidecar_online === false,
				} );

				if ( context === 'media' && cell.parentNode ) {
					var metaNodes = cell.parentNode.querySelectorAll( '.svopt-media-meta' );
					Array.prototype.forEach.call( metaNodes, function ( node ) {
						node.style.display = 'none';
					} );
				}

				if ( typeof onAfterQueue === 'function' ) {
					onAfterQueue();
				}
			} )
			.catch( function ( err ) {
				Array.prototype.forEach.call( buttons, function ( b ) {
					b.disabled = false;
				} );
				var errDiv = document.createElement( 'div' );
				errDiv.className = 'svopt-media-error';
				errDiv.textContent = err && err.message ? err.message : __( 'Could not queue video for optimization.', 'sidecar-video-optimizer' );
				cell.appendChild( errDiv );
			} );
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

		var isRemote = sidecar.mode === 'remote';
		var isLocal = sidecar.mode === 'local';
		var workerUploadsDir = sidecar.worker_uploads_dir ? String( sidecar.worker_uploads_dir ) : '';
		var state = sanitizeClassToken( sidecar.state || 'offline', 'offline' );
		banner.className = 'svopt-live-banner svopt-state-' + state;

		var modeLabel;
		if ( isLocal ) {
			modeLabel = workerUploadsDir
				? sprintf(
						/* translators: %s: container uploads mount path */
						__( 'Local (%s)', 'sidecar-video-optimizer' ),
						workerUploadsDir
				  )
				: __( 'Local', 'sidecar-video-optimizer' );
		} else if ( isRemote ) {
			modeLabel = __( 'Remote', 'sidecar-video-optimizer' );
		} else {
			modeLabel = __( 'Not connected yet', 'sidecar-video-optimizer' );
		}
		setText( 'svopt-row-mode', modeLabel );

		var encoder = sidecar.hw_accel_label
			? String( sidecar.hw_accel_label )
			: sidecar.nvenc_available
				? __( 'NVIDIA NVENC', 'sidecar-video-optimizer' )
				: sidecar.vaapi_available
					? __( 'VAAPI GPU', 'sidecar-video-optimizer' )
					: __( 'CPU libx264', 'sidecar-video-optimizer' );
		setText( 'svopt-encoder-badge', encoder );

		var headline;
		if ( state === 'processing' ) {
			headline = sidecar.current_file
				? sprintf(
						/* translators: %s: relative file path */
						__( 'Sidecar Processing — %s', 'sidecar-video-optimizer' ),
						sidecar.current_file
				  )
				: __( 'Sidecar Processing — Transcoding video…', 'sidecar-video-optimizer' );
		} else if ( state === 'paused' ) {
			headline = __( 'Sidecar Paused (Optimization disabled in settings)', 'sidecar-video-optimizer' );
		} else if ( state === 'idle' ) {
			headline = __( 'Sidecar Online', 'sidecar-video-optimizer' );
		} else {
			headline = __( 'Sidecar Offline', 'sidecar-video-optimizer' );
		}
		setText( 'svopt-status-headline', headline );

		var subline;
		if ( state !== 'offline' ) {
			subline = isRemote
				? __( 'Connected · Optimizing videos remotely', 'sidecar-video-optimizer' )
				: __( 'Connected · Optimizing videos locally', 'sidecar-video-optimizer' );
		} else if ( typeof sidecar.heartbeat_age === 'number' ) {
			subline = sprintf(
				/* translators: %s: elapsed time since sidecar container was last seen */
				__( 'Last seen %s ago — ensure the sidecar container is running (see connection details below).', 'sidecar-video-optimizer' ),
				formatElapsed( sidecar.heartbeat_age )
			);
		} else {
			subline = __(
				'Start your Docker sidecar with WP_SITE_1_URL and WP_SITE_1_SECRET (see connection details below).',
				'sidecar-video-optimizer'
			);
		}
		setText( 'svopt-status-subline', subline );

		var uploadsBox = byId( 'svopt-uploads-missing' );
		if ( uploadsBox ) {
			var uploadsP = uploadsBox.querySelector( 'p' );
			if ( sidecar.uploads_missing ) {
				if ( uploadsP ) {
					uploadsP.textContent = sprintf(
						/* translators: %s: configured container uploads directory path */
						__(
							'WP_SITE_N_UPLOADS_DIR (%s) is set in Docker, but that folder is not mounted inside the container. Uncomment and set the matching "volumes:" line in docker-compose.yml, or comment out WP_SITE_N_UPLOADS_DIR to connect remotely.',
							'sidecar-video-optimizer'
						),
						workerUploadsDir || '/uploads/site1'
					);
				}
				uploadsBox.hidden = false;
			} else {
				if ( uploadsP ) {
					uploadsP.textContent = '';
				}
				uploadsBox.hidden = true;
			}
		}

		var versionBox = byId( 'svopt-version-mismatch' );
		if ( versionBox ) {
			var versionP = versionBox.querySelector( 'p' );
			var versionMsg = sidecar.online && sidecar.version_compatible === false && sidecar.version_mismatch_message
				? String( sidecar.version_mismatch_message )
				: '';
			if ( versionMsg ) {
				if ( versionP ) {
					versionP.textContent = versionMsg;
				}
				versionBox.hidden = false;
			} else {
				if ( versionP ) {
					versionP.textContent = '';
				}
				versionBox.hidden = true;
			}
		}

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

		var workerVer = sidecar.worker_version ? String( sidecar.worker_version ).trim() : '';
		var workerVerLabel = workerVer ? ( /^\d/.test( workerVer ) ? 'v' + workerVer : workerVer ) : '';
		setText(
			'svopt-row-sidecar',
			stateLabel( state ) + ' · ' + encoder + ( workerVerLabel ? ' · ' + workerVerLabel : '' )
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

		var failedCount = Number( stats.failed_count || 0 );
		var subText = failedCount > 0
			? sprintf(
					/* translators: 1: pending newly uploaded count, 2: older untracked count, 3: failed job count */
					__( '%1$d newly uploaded · %2$d older untracked · %3$d failed', 'sidecar-video-optimizer' ),
					stats.pending_count || 0,
					stats.untracked_count || 0,
					failedCount
			  )
			: sprintf(
					/* translators: 1: pending newly uploaded count, 2: older untracked count */
					__( '%1$d newly uploaded · %2$d older untracked', 'sidecar-video-optimizer' ),
					stats.pending_count || 0,
					stats.untracked_count || 0
			  );
		setText( 'svopt-kpi-unprocessed-sub', subText );

		var retryForm = byId( 'svopt-retry-failed-form' );
		if ( retryForm ) {
			retryForm.hidden = failedCount <= 0;
		}

		if ( ( stats.total_orig_bytes || 0 ) > 0 ) {
			var pct = Number( stats.saved_percent || 0 );
			var pctText = ( stats.total_saved_bytes || 0 ) < 0
				? '+' + Math.abs( pct ).toFixed( 1 ) + '%'
				: pct.toFixed( 1 ) + '%';
			setText( 'svopt-kpi-saved', ( stats.total_saved_formatted || '0 B' ) + ' (' + pctText + ')' );
			var savedSub =
				( stats.total_orig_formatted || '0 B' ) + ' -> ' + ( stats.total_opt_formatted || '0 B' );
			var dedupCount = Number( stats.deduplicated_count || 0 );
			if ( dedupCount > 0 ) {
				savedSub +=
					' · ' +
					sprintf(
						/* translators: %d: number of deduplicated shared videos */
						_n( '%d duplicate shared', '%d duplicates shared', dedupCount, 'sidecar-video-optimizer' ),
						dedupCount
					);
			}
			setText( 'svopt-kpi-saved-sub', savedSub );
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
			link.href = safeAdminUrl( item.edit_url );
			link.textContent = item.title || '#' + item.id;
			titleTd.appendChild( link );
			tr.appendChild( titleTd );

			var statusTd = document.createElement( 'td' );
			var statusCell = document.createElement( 'div' );
			populateStatusCell( statusCell, {
				id: item.id,
				status: item.status || 'untracked',
				ext: item.ext || '',
				lastError: item.last_error || '',
				context: 'settings',
			} );
			statusTd.appendChild( statusCell );
			tr.appendChild( statusTd );

			var codecTd = document.createElement( 'td' );
			if ( item.source_codec && item.codec ) {
				codecTd.textContent = item.source_codec + ' -> ' + item.codec;
			} else {
				codecTd.textContent = item.codec || '—';
			}
			tr.appendChild( codecTd );

			var sizeTd = document.createElement( 'td' );
			if ( item.status === 'deduplicated' && ( item.orig_bytes || 0 ) > 0 ) {
				sizeTd.textContent = item.orig_formatted + ' -> ' + __( '0 B (shared)', 'sidecar-video-optimizer' );
			} else if ( ( item.orig_bytes || 0 ) > 0 && ( item.opt_bytes || 0 ) > 0 ) {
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
		var removeAudioCheckbox = byId( 'svopt_remove_audio' );

		function isAudioRemoved() {
			return !! ( removeAudioCheckbox && removeAudioCheckbox.checked );
		}

		function getAudioKbps() {
			if ( isAudioRemoved() ) {
				return 0;
			}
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

			var audioRemoved = isAudioRemoved();
			var audioKbps = getAudioKbps();
			var estMb = ( ( clamped * 1000 + audioKbps ) * 60 ) / 8000;
			if ( audioRemoved ) {
				setText(
					targetId,
					sprintf(
						/* translators: %s: estimated size in MB */
						__( 'Est. max ~%s MB / 1 min video (silent — audio stripped)', 'sidecar-video-optimizer' ),
						estMb.toFixed( 1 )
					)
				);
			} else {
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

		if ( removeAudioCheckbox ) {
			removeAudioCheckbox.addEventListener( 'change', function () {
				Array.prototype.forEach.call( inputs, updateEstimate );
			} );
		}
	}

	function initRemoteConnectionControls() {
		var confirmForms = document.querySelectorAll( 'form[data-svopt-confirm]' );
		Array.prototype.forEach.call( confirmForms, function ( form ) {
			form.addEventListener( 'submit', function ( evt ) {
				var msg = form.getAttribute( 'data-svopt-confirm' );
				if ( msg && ! window.confirm( msg ) ) {
					evt.preventDefault();
				}
			} );
		} );

		var copyButtons = document.querySelectorAll( '.svopt-copy-btn' );
		Array.prototype.forEach.call( copyButtons, function ( btn ) {
			btn.addEventListener( 'click', function () {
				var targetId = btn.getAttribute( 'data-svopt-copy-target' );
				var el = targetId ? byId( targetId ) : null;
				if ( ! el ) {
					return;
				}
				var value = el.value || '';
				var originalText = btn.textContent;

				function showCopied() {
					btn.textContent = __( 'Copied!', 'sidecar-video-optimizer' );
					window.setTimeout( function () {
						btn.textContent = originalText;
					}, 1500 );
				}

				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( value ).then( showCopied ).catch( function () {} );
				} else {
					var wasPassword = el.type === 'password';
					if ( wasPassword ) {
						el.type = 'text';
					}
					el.select();
					try {
						document.execCommand( 'copy' );
						showCopied();
					} catch ( e ) {
						// Ignore fallback copy error.
					}
					if ( wasPassword ) {
						el.type = 'password';
					}
				}
			} );
		} );
	}

	function bootDashboard() {
		initBitrateControls();
		initRemoteConnectionControls();

		var onAfterQueueCallback = null;
		initVideoActionControls( function () {
			if ( typeof onAfterQueueCallback === 'function' ) {
				onAfterQueueCallback();
			}
		} );

		if ( ! byId( 'svopt-live-banner' ) ) {
			return;
		}

		var timerId = null;
		var latestRecentItems = [];
		var toggleActivityBtn = byId( 'svopt-toggle-activity-btn' );
		var initialTotal = toggleActivityBtn ? Number( toggleActivityBtn.getAttribute( 'data-total' ) || 0 ) : 0;
		var activityState = {
			expanded: false,
			pageSize: 50,
			loadedItems: [],
			total: initialTotal,
			hasMore: false,
			loading: false,
		};

		function updateActivityChrome() {
			var titleEl = byId( 'svopt-activity-title' );
			var footerEl = byId( 'svopt-activity-footer' );
			var loadMoreBtn = byId( 'svopt-load-more-activity-btn' );

			if ( titleEl ) {
				titleEl.textContent = activityState.expanded
					? __( 'All Video Activity', 'sidecar-video-optimizer' )
					: __( 'Recent Video Activity', 'sidecar-video-optimizer' );
			}

			if ( toggleActivityBtn ) {
				if ( activityState.expanded ) {
					toggleActivityBtn.hidden = false;
					toggleActivityBtn.textContent = __( 'Show Recent Only', 'sidecar-video-optimizer' );
				} else {
					toggleActivityBtn.hidden = activityState.total <= 5;
					toggleActivityBtn.textContent = sprintf(
						/* translators: %d: total number of videos */
						__( 'Show All Activity (%d)', 'sidecar-video-optimizer' ),
						activityState.total
					);
				}
			}

			if ( footerEl ) {
				footerEl.hidden = ! activityState.expanded;
				if ( activityState.expanded ) {
					setText(
						'svopt-activity-count',
						sprintf(
							/* translators: 1: loaded video count, 2: total video count */
							__( 'Showing %1$d of %2$d videos', 'sidecar-video-optimizer' ),
							activityState.loadedItems.length,
							activityState.total
						)
					);
				}
			}

			if ( loadMoreBtn ) {
				loadMoreBtn.hidden = ! ( activityState.expanded && activityState.hasMore );
				loadMoreBtn.disabled = activityState.loading;
			}
		}

		function fetchActivityPage( limit, offset, append ) {
			if ( activityState.loading ) {
				return Promise.resolve();
			}
			activityState.loading = true;
			updateActivityChrome();

			return apiFetch( {
				path:
					'/sidecar-video-optimizer/v1/activity?limit=' +
					encodeURIComponent( limit ) +
					'&offset=' +
					encodeURIComponent( offset ),
			} )
				.then( function ( resp ) {
					if ( ! resp || ! Array.isArray( resp.items ) ) {
						return;
					}
					activityState.total = Number( resp.total || 0 );
					activityState.hasMore = !! resp.has_more;
					activityState.loadedItems = append
						? activityState.loadedItems.concat( resp.items )
						: resp.items;
					if ( activityState.expanded ) {
						renderRecent( activityState.loadedItems );
					}
				} )
				.catch( function () {
					// Preserve current rows on transient poll error.
				} )
				.finally( function () {
					activityState.loading = false;
					updateActivityChrome();
				} );
		}

		if ( toggleActivityBtn ) {
			toggleActivityBtn.addEventListener( 'click', function () {
				if ( activityState.expanded ) {
					activityState.expanded = false;
					updateActivityChrome();
					if ( latestRecentItems.length > 0 ) {
						renderRecent( latestRecentItems );
					} else {
						fetchActivityPage( 5, 0, false ).then( function () {
							renderRecent( activityState.loadedItems );
						} );
					}
				} else {
					activityState.expanded = true;
					fetchActivityPage( activityState.pageSize, 0, false );
				}
			} );
		}

		var loadMoreActivityBtn = byId( 'svopt-load-more-activity-btn' );
		if ( loadMoreActivityBtn ) {
			loadMoreActivityBtn.addEventListener( 'click', function () {
				if ( ! activityState.expanded || ! activityState.hasMore ) {
					return;
				}
				fetchActivityPage( activityState.pageSize, activityState.loadedItems.length, true );
			} );
		}

		function clearTimer() {
			if ( timerId !== null ) {
				window.clearTimeout( timerId );
				timerId = null;
			}
		}

		function nextDelay( data ) {
			var state = data && data.sidecar ? data.sidecar.state : 'offline';
			var pending = data && data.stats ? ( data.stats.pending_count || 0 ) + ( data.stats.sync_queue_count || 0 ) : 0;
			if ( state === 'processing' || pending > 0 ) {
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
					latestRecentItems = Array.isArray( data.recent_videos ) ? data.recent_videos : [];
					if ( data.stats && typeof data.stats.total_videos === 'number' ) {
						activityState.total = data.stats.total_videos;
					}
					if ( activityState.expanded ) {
						var visibleLimit = Math.min( 200, Math.max( activityState.pageSize, activityState.loadedItems.length ) );
						fetchActivityPage( visibleLimit, 0, false );
					} else {
						renderRecent( latestRecentItems );
						updateActivityChrome();
					}
					setText( 'svopt-live-indicator', __( 'Live auto-refresh active', 'sidecar-video-optimizer' ) );
					schedule( nextDelay( data ) );
				} )
				.catch( function () {
					setText( 'svopt-live-indicator', __( 'Auto-refresh retrying…', 'sidecar-video-optimizer' ) );
					schedule( config.pollIdleMs || 10000 );
				} );
		}

		onAfterQueueCallback = refreshDashboard;

		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				clearTimer();
			} else {
				refreshDashboard();
			}
		} );

		updateActivityChrome();
		schedule( config.pollActiveMs || 4000 );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', bootDashboard );
	} else {
		bootDashboard();
	}
} )( window.wp );
