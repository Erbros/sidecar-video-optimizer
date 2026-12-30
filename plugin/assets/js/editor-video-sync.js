( function ( wp ) {
	'use strict';

	if (
		! wp ||
		! wp.hooks ||
		! wp.compose ||
		! wp.element ||
		! wp.components ||
		! wp.data ||
		! wp.blockEditor ||
		! wp.apiFetch ||
		! wp.i18n
	) {
		return;
	}

	var addFilter = wp.hooks.addFilter;
	var createHigherOrderComponent = wp.compose.createHigherOrderComponent;
	var createElement = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useState = wp.element.useState;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var Button = wp.components.Button;
	var Notice = wp.components.Notice;
	var PanelBody = wp.components.PanelBody;
	var Spinner = wp.components.Spinner;
	var select = wp.data.select;
	var dispatch = wp.data.dispatch;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	var config = window.svoptEditorConfig || {
		enabled: true,
		autoFeaturedImage: true,
		sidecarOnline: false,
		pollIntervalMs: 2500,
		maxPollIntervalMs: 10000,
	};

	function formatStatusLabel( status, isSidecarOnline ) {
		switch ( status ) {
			case 'pending':
				return isSidecarOnline
					? __( 'Optimizing in background…', 'sidecar-video-optimizer' )
					: __( 'Queued — waiting for sidecar', 'sidecar-video-optimizer' );
			case 'transcoded':
				return __( 'Optimized (H.264 MP4)', 'sidecar-video-optimizer' );
			case 'fast_path':
				return __( 'Fast-path (already compliant)', 'sidecar-video-optimizer' );
			case 'deduplicated':
				return __( 'Deduplicated (reused existing MP4)', 'sidecar-video-optimizer' );
			case 'stale':
				return __( 'Timed out — check sidecar', 'sidecar-video-optimizer' );
			case 'failed':
				return __( 'Optimization failed', 'sidecar-video-optimizer' );
			default:
				return __( 'Not optimized', 'sidecar-video-optimizer' );
		}
	}

	function ProcessingVideoPlaceholder( props ) {
		var blockProps = useBlockProps( {
			className: 'wp-block-video svopt-processing-block',
		} );

		var elapsedText =
			props.elapsed > 0
				? sprintf(
						/* translators: %d: elapsed seconds */
						__( 'Elapsed: %ds', 'sidecar-video-optimizer' ),
						props.elapsed
				  )
				: '';

		return createElement(
			'figure',
			blockProps,
			createElement(
				'div',
				{
					className: 'svopt-processing-card',
					role: 'status',
					'aria-live': 'polite',
				},
				createElement( Spinner ),
				createElement(
					'p',
					{ className: 'svopt-processing-title' },
					__( 'Optimizing video for web playback…', 'sidecar-video-optimizer' )
				),
				createElement(
					'p',
					{ className: 'svopt-processing-subtitle' },
					__(
						'The player and poster image will update automatically when ready. You can keep editing or save your post while this runs.',
						'sidecar-video-optimizer'
					)
				),
				elapsedText
					? createElement(
							'p',
							{ className: 'svopt-processing-elapsed' },
							elapsedText
					  )
					: null,
				createElement(
					Button,
					{
						variant: 'tertiary',
						size: 'small',
						onClick: props.onPreviewRaw,
					},
					__( 'Preview original video anyway', 'sidecar-video-optimizer' )
				)
			)
		);
	}

	var withVideoOptimizerSync = createHigherOrderComponent( function ( BlockEdit ) {
		return function VideoOptimizerEdit( props ) {
			if ( props.name !== 'core/video' ) {
				return createElement( BlockEdit, props );
			}

			var attributes = props.attributes || {};
			var setAttributes = props.setAttributes;
			var id = typeof attributes.id === 'number' ? attributes.id : 0;
			var src = typeof attributes.src === 'string' ? attributes.src : '';
			var poster = typeof attributes.poster === 'string' ? attributes.poster : '';
			var isUploadingBlob = src.indexOf( 'blob:' ) === 0;

			var wasBlobRef = useRef( false );
			var prevIdRef = useRef( id );
			var latestAttrsRef = useRef( { src: src, poster: poster } );
			var appliedVersionRef = useRef( '' );
			var wasPendingRef = useRef( false );

			latestAttrsRef.current = { src: src, poster: poster };

			if ( isUploadingBlob ) {
				wasBlobRef.current = true;
			}

			var stateTuple = useState( null );
			var status = stateTuple[ 0 ];
			var setStatus = stateTuple[ 1 ];

			var versionTuple = useState( '' );
			var version = versionTuple[ 0 ];
			var setVersion = versionTuple[ 1 ];

			var elapsedTuple = useState( 0 );
			var elapsed = elapsedTuple[ 0 ];
			var setElapsed = elapsedTuple[ 1 ];

			var previewTuple = useState( false );
			var allowRawPreview = previewTuple[ 0 ];
			var setAllowRawPreview = previewTuple[ 1 ];

			var sidecarTuple = useState( Boolean( config.sidecarOnline ) );
			var sidecarOnline = sidecarTuple[ 0 ];
			var setSidecarOnline = sidecarTuple[ 1 ];

			var errorTuple = useState( '' );
			var lastError = errorTuple[ 0 ];
			var setLastError = errorTuple[ 1 ];

			var pollTuple = useState( 0 );
			var pollTrigger = pollTuple[ 0 ];
			var setPollTrigger = pollTuple[ 1 ];

			if ( prevIdRef.current !== id ) {
				prevIdRef.current = id;
				appliedVersionRef.current = '';
				wasPendingRef.current = false;
			}

			useEffect(
				function () {
					if ( ! id || id <= 0 || isUploadingBlob ) {
						if ( ! id ) {
							setStatus( null );
							setVersion( '' );
							setElapsed( 0 );
							setLastError( '' );
							setAllowRawPreview( false );
						}
						return undefined;
					}

					var cancelled = false;
					var timerId = null;
					var consecutiveErrors = 0;
					var finished = false;

					function clearTimer() {
						if ( timerId !== null ) {
							window.clearTimeout( timerId );
							timerId = null;
						}
					}

					function computeDelay( elapsedSec, isOnline ) {
						var base = config.pollIntervalMs || 2500;
						var max = config.maxPollIntervalMs || 10000;
						if ( ! isOnline || elapsedSec >= 180 ) {
							return max;
						}
						if ( elapsedSec >= 60 ) {
							return Math.min( 5000, max );
						}
						return base;
					}

					function scheduleNext( delayMs ) {
						clearTimer();
						if ( cancelled || finished || document.hidden ) {
							return;
						}
						timerId = window.setTimeout( fetchStatus, delayMs );
					}

					function applyCompletedState( data ) {
						var transitioned = wasPendingRef.current || wasBlobRef.current;
						wasPendingRef.current = false;
						wasBlobRef.current = false;
						finished = true;

						var nextVer = data.version || '';
						setStatus( data.status );
						setVersion( nextVer );
						setElapsed( data.elapsed || 0 );
						setLastError( '' );

						var applyKey = data.id + '|' + nextVer;
						var updates = {};

						if ( data.src && latestAttrsRef.current.src !== data.src ) {
							updates.src = data.src;
						}
						if (
							data.poster &&
							! latestAttrsRef.current.poster &&
							appliedVersionRef.current !== applyKey
						) {
							updates.poster = data.poster;
						}

						appliedVersionRef.current = applyKey;

						if ( Object.keys( updates ).length > 0 ) {
							setAttributes( updates );
						}

						if ( transitioned && data.auto_featured_image && data.poster_id > 0 ) {
							var editorSelect = select( 'core/editor' );
							var editorDispatch = dispatch( 'core/editor' );
							if (
								editorSelect &&
								editorSelect.getEditedPostAttribute &&
								editorDispatch &&
								editorDispatch.editPost
							) {
								var currentFeatured = editorSelect.getEditedPostAttribute( 'featured_media' );
								if ( ! currentFeatured ) {
									editorDispatch.editPost( { featured_media: data.poster_id } );
								}
							}
						}

						if ( transitioned ) {
							var noticesDispatch = dispatch( 'core/notices' );
							if ( noticesDispatch && noticesDispatch.createNotice ) {
								noticesDispatch.createNotice(
									'success',
									__( 'Video optimized and player updated.', 'sidecar-video-optimizer' ),
									{
										type: 'snackbar',
										isDismissible: true,
									}
								);
							}
						}
					}

					function fetchStatus() {
						if ( cancelled ) {
							return;
						}

						apiFetch( { path: '/sidecar-video-optimizer/v1/status/' + id } )
							.then( function ( data ) {
								if ( cancelled || ! data ) {
									return;
								}

								consecutiveErrors = 0;

								var nextSidecarOnline =
									typeof data.sidecar_online === 'boolean'
										? data.sidecar_online
										: Boolean( config.sidecarOnline );
								if ( typeof data.sidecar_online === 'boolean' ) {
									setSidecarOnline( data.sidecar_online );
								}

								if ( data.status === 'pending' ) {
									wasPendingRef.current = true;
									setStatus( 'pending' );
									setLastError( '' );
									setElapsed( data.elapsed || 0 );
									scheduleNext( computeDelay( data.elapsed || 0, nextSidecarOnline ) );
								} else if (
									data.status === 'transcoded' ||
									data.status === 'fast_path' ||
									data.status === 'deduplicated'
								) {
									applyCompletedState( data );
								} else if ( data.status === 'stale' ) {
									wasPendingRef.current = true;
									wasBlobRef.current = false;
									setStatus( 'stale' );
									setElapsed( data.elapsed || 0 );
									scheduleNext( config.maxPollIntervalMs || 10000 );
								} else if ( data.status === 'failed' ) {
									wasPendingRef.current = false;
									wasBlobRef.current = false;
									finished = true;
									setStatus( 'failed' );
									setLastError( typeof data.last_error === 'string' ? data.last_error : '' );
									setElapsed( data.elapsed || 0 );
								} else {
									wasBlobRef.current = false;
									finished = true;
									setStatus( 'idle' );
								}
							} )
							.catch( function () {
								if ( cancelled ) {
									return;
								}

								consecutiveErrors += 1;
								if ( ( wasPendingRef.current || wasBlobRef.current ) && consecutiveErrors < 3 ) {
									scheduleNext( 5000 );
								} else if ( wasPendingRef.current || wasBlobRef.current ) {
									wasBlobRef.current = false;
									finished = true;
									setStatus( 'stale' );
								} else {
									finished = true;
									setStatus( 'idle' );
								}
							} );
					}

					function handleVisibilityChange() {
						if ( document.hidden ) {
							clearTimer();
						} else if ( ! finished && ! cancelled ) {
							fetchStatus();
						}
					}

					document.addEventListener( 'visibilitychange', handleVisibilityChange );
					fetchStatus();

					return function () {
						cancelled = true;
						clearTimer();
						document.removeEventListener( 'visibilitychange', handleVisibilityChange );
					};
				},
				[ id, pollTrigger, isUploadingBlob ]
			);

			var effectiveStatus =
				! isUploadingBlob && status === null && wasBlobRef.current && config.enabled && sidecarOnline && id > 0
					? 'pending'
					: status;

			var showPlaceholder = effectiveStatus === 'pending' && sidecarOnline && ! allowRawPreview;
			var blockKey = version ? props.clientId + '-' + version : props.clientId;
			var inspectorStatus = effectiveStatus || 'idle';

			var inspectorPanel =
				id > 0
					? createElement(
							InspectorControls,
							null,
							createElement(
								PanelBody,
								{
									title: __( 'Sidecar Video Optimizer', 'sidecar-video-optimizer' ),
									initialOpen:
										effectiveStatus === 'pending' ||
										effectiveStatus === 'stale' ||
										effectiveStatus === 'failed',
								},
								createElement(
									'p',
									{ className: 'svopt-inspector-status' },
									createElement( 'strong', null, __( 'Status: ', 'sidecar-video-optimizer' ) ),
									formatStatusLabel( inspectorStatus, sidecarOnline )
								),
								effectiveStatus === 'failed' && lastError
									? createElement(
											Notice,
											{
												status: 'error',
												isDismissible: false,
											},
											lastError
									  )
									: null,
								effectiveStatus === 'pending' && allowRawPreview
									? createElement(
											Notice,
											{
												status: 'info',
												isDismissible: false,
											},
											__(
												'Previewing the unoptimized upload. The player will refresh automatically once optimization completes.',
												'sidecar-video-optimizer'
											)
									  )
									: null,
								effectiveStatus === 'pending' ||
									effectiveStatus === 'stale' ||
									effectiveStatus === 'failed' ||
									effectiveStatus === 'idle'
									? createElement(
											Button,
											{
												variant: 'secondary',
												size: 'small',
												onClick: function () {
													setPollTrigger( function ( count ) {
														return count + 1;
													} );
												},
											},
											__( 'Check optimization status', 'sidecar-video-optimizer' )
									  )
									: null
							)
					  )
					: null;

			return createElement(
				Fragment,
				null,
				showPlaceholder
					? createElement( ProcessingVideoPlaceholder, {
							elapsed: elapsed,
							onPreviewRaw: function () {
								setAllowRawPreview( true );
							},
					  } )
					: createElement(
							BlockEdit,
							Object.assign( {}, props, {
								key: blockKey,
							} )
					  ),
				inspectorPanel
			);
		};
	}, 'withVideoOptimizerSync' );

	addFilter(
		'editor.BlockEdit',
		'sidecar-video-optimizer/live-video-sync',
		withVideoOptimizerSync
	);
} )( window.wp );
