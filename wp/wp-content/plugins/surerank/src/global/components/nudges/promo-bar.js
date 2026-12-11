import { __ } from '@wordpress/i18n';
import { ArrowRight, X } from 'lucide-react';
import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const PART_CLASSES = {
	plain: '',
	bold: 'font-bold',
	accent: 'font-bold text-green-400',
	strike: 'line-through opacity-60',
};

const MINUTE_IN_MS = 60 * 1000;

/**
 * Where this browser keeps a user's dismissed promotion ids, beside the
 * server's copy. Per user, so admins sharing a browser keep their own.
 *
 * @since x.x.x
 * @param {number} user User id.
 * @return {string} Storage key.
 */
const dismissedKey = ( user ) => `surerank_dismissed_promotions_${ user }`;

/**
 * Promotion ids this user dismissed in this browser.
 *
 * @since x.x.x
 * @param {number} user User id.
 * @return {Array<string>} Dismissed ids, empty when storage is unavailable.
 */
const getLocallyDismissed = ( user ) => {
	try {
		const ids = JSON.parse(
			window.localStorage.getItem( dismissedKey( user ) ) || '[]'
		);
		return Array.isArray( ids ) ? ids : [];
	} catch ( error ) {
		return [];
	}
};

/**
 * Remember a dismissal in this browser too, so a save that fails on the
 * server cannot bring the bar back on the next page.
 *
 * @since x.x.x
 * @param {number} user User id.
 * @param {string} id   Promotion id.
 */
const rememberDismissed = ( user, id ) => {
	try {
		window.localStorage.setItem(
			dismissedKey( user ),
			JSON.stringify( [
				...new Set( [ ...getLocallyDismissed( user ), id ] ),
			] )
		);
	} catch ( error ) {
		// Storage can be off, as in some private windows; the server copy still applies.
	}
};

/**
 * Save the dismissal on the server, for every browser the user signs in from.
 *
 * @since x.x.x
 * @param {string} id Promotion id.
 * @return {Promise<boolean>} Whether the server saved it.
 */
const saveDismissed = ( id ) =>
	apiFetch( {
		path: '/surerank/v1/nudges/dismiss-promotion',
		method: 'POST',
		data: { id },
	} ).then(
		( response ) => !! response?.success,
		() => false
	);

/**
 * One full run of the segments, each followed by a star. Rendered twice so the
 * marquee loops without a gap. With reduced motion the copy is dropped and the
 * single run wraps onto more lines, so every offer can be read without scrolling.
 *
 * @since x.x.x
 * @param {Object}  props        Component props.
 * @param {Array}   props.items  Segments, each a list of `{ text, style }` parts.
 * @param {boolean} props.hidden Hide this copy from assistive tech.
 */
const Run = ( { items, hidden = false } ) => (
	<div
		className={ `flex shrink-0 items-center gap-6 pr-6 motion-reduce:shrink motion-reduce:flex-wrap motion-reduce:gap-y-1 motion-reduce:pr-0 ${
			hidden ? 'motion-reduce:hidden' : ''
		}` }
		aria-hidden={ hidden || undefined }
	>
		{ items.map( ( parts, index ) => (
			<span
				key={ index }
				className="inline-flex items-center gap-6 motion-reduce:min-w-0 motion-reduce:gap-3"
			>
				<span className="inline-flex items-center gap-1.5 whitespace-nowrap motion-reduce:min-w-0 motion-reduce:flex-wrap motion-reduce:whitespace-normal">
					{ parts.map( ( part, partIndex ) => (
						<span
							key={ partIndex }
							className={ PART_CLASSES[ part.style ] || '' }
						>
							{ part.text }
						</span>
					) ) }
				</span>
				<span className="text-green-400" aria-hidden="true">
					✦
				</span>
			</span>
		) ) }
	</div>
);

/**
 * Scrolling sale bar above the admin header.
 *
 * The server sends it only while the sale is live, to users who manage the
 * site and have not dismissed it. The end time is checked again every minute,
 * so it also goes away from a tab left open past the end of the sale.
 *
 * A dismissal is kept in the browser as well as on the server. If the
 * server never got it, the bar still stays hidden and the save is sent again.
 *
 * @since x.x.x
 */
const PromoBar = () => {
	const promotion = window?.surerank_globals?.promotion;
	const endsAt = ( promotion?.ends_at || 0 ) * 1000;
	const [ isDismissed, setIsDismissed ] = useState( () =>
		getLocallyDismissed( promotion?.user ).includes( promotion?.id )
	);
	const [ now, setNow ] = useState( () => Date.now() );
	const [ saveFailed, setSaveFailed ] = useState( false );
	const dismissButton = useRef( null );

	// The server sent the bar although this browser dismissed it: the save never landed.
	useEffect( () => {
		if ( promotion?.id && isDismissed ) {
			saveDismissed( promotion.id );
		}
		// Only once, on load.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Put keyboard focus back on Dismiss when the bar returns after a failed save.
	useEffect( () => {
		if ( saveFailed ) {
			dismissButton.current?.focus();
		}
	}, [ saveFailed ] );

	// A dismissal in another tab hides it here too.
	useEffect( () => {
		const onStorage = ( event ) => {
			if (
				event.key === dismissedKey( promotion?.user ) &&
				getLocallyDismissed( promotion?.user ).includes( promotion?.id )
			) {
				setIsDismissed( true );
			}
		};
		window.addEventListener( 'storage', onStorage );
		return () => window.removeEventListener( 'storage', onStorage );
	}, [ promotion?.id, promotion?.user ] );

	useEffect( () => {
		if ( ! endsAt ) {
			return;
		}
		const timer = setInterval( () => setNow( Date.now() ), MINUTE_IN_MS );
		return () => clearInterval( timer );
	}, [ endsAt ] );

	if (
		! promotion?.items?.length ||
		! promotion?.cta?.url ||
		isDismissed ||
		now >= endsAt
	) {
		return null;
	}

	// Saved nowhere (server refused and browser storage is off): bring the bar back so the user can retry.
	const handleDismiss = () => {
		setIsDismissed( true );
		setSaveFailed( false );
		rememberDismissed( promotion.user, promotion.id );
		saveDismissed( promotion.id ).then( ( saved ) => {
			if (
				! saved &&
				! getLocallyDismissed( promotion.user ).includes( promotion.id )
			) {
				setSaveFailed( true );
				setIsDismissed( false );
			}
		} );
	};

	return (
		<section
			className="group relative flex min-w-0 items-center gap-3 bg-background-brand motion-reduce:flex-wrap px-4 py-2.5 text-sm text-white"
			aria-label={ __( 'Promotion', 'surerank' ) }
		>
			{ promotion.badge && (
				<span className="hidden shrink-0 items-center gap-1.5 rounded-full border border-solid border-green-400 px-2.5 py-0.5 text-xs font-bold uppercase tracking-wider text-green-400 sm:inline-flex">
					<span className="size-1.5 rounded-full bg-green-400" />
					{ promotion.badge }
				</span>
			) }

			<div className="relative min-w-0 flex-1 overflow-hidden motion-reduce:basis-full sm:motion-reduce:basis-0 [mask-image:linear-gradient(to_right,transparent,#000_24px,#000_calc(100%-24px),transparent)] motion-reduce:[mask-image:none]">
				<div className="flex w-max animate-surerank-marquee group-hover:[animation-play-state:paused] group-focus-within:[animation-play-state:paused] motion-reduce:w-auto motion-reduce:animate-none">
					<Run items={ promotion.items } />
					<Run items={ promotion.items } hidden />
				</div>
			</div>

			<a
				href={ promotion.cta.url }
				target="_blank"
				rel="noopener noreferrer"
				className="inline-flex shrink-0 items-center gap-1 rounded-md bg-green-400 px-3 py-1.5 text-sm font-bold text-green-950 no-underline hover:bg-green-300 hover:text-green-950 focus:text-green-950"
			>
				{ promotion.cta.label }
				<ArrowRight className="size-4" aria-hidden="true" />
			</a>

			{ saveFailed && (
				<span role="alert" className="shrink-0 text-xs text-white">
					{ __( 'Could not dismiss. Please try again.', 'surerank' ) }
				</span>
			) }

			<button
				ref={ dismissButton }
				type="button"
				onClick={ handleDismiss }
				className="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-md border border-solid border-white/35 bg-transparent px-2 py-1.5 text-sm font-semibold text-white hover:bg-white/10"
				aria-label={ __( 'Dismiss promotion', 'surerank' ) }
			>
				<X className="size-4" aria-hidden="true" />
				<span className="hidden md:inline">
					{ __( 'Dismiss', 'surerank' ) }
				</span>
			</button>
		</section>
	);
};

export default PromoBar;
