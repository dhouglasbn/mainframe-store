import apiFetch from '@wordpress/api-fetch';
import { useSyncExternalStore } from 'react';
import { __, sprintf } from '@wordpress/i18n';

/**
 * State shared by every promotion slot on the page: the dismissal, so
 * dismissing the top bar also hides the Upgrade card offer without a reload,
 * and one minute tick for all countdowns. The server stores the dismissal per
 * user, for good.
 */
const MINUTE_IN_MS = 60 * 1000;
const listeners = new Set();
let isDismissed = false;
let now = Date.now();
let timer = null;

const notify = () => listeners.forEach( ( listener ) => listener() );

const subscribe = ( listener ) => {
	listeners.add( listener );
	// Tick only while the server sent a live promotion.
	if ( ! timer && window.prestoPlayer?.promotion ) {
		timer = setInterval( () => {
			now = Date.now();
			notify();
		}, MINUTE_IN_MS );
	}
	return () => {
		listeners.delete( listener );
		if ( ! listeners.size ) {
			clearInterval( timer );
			timer = null;
		}
	};
};

const getDismissed = () => isDismissed;
const getNow = () => now;

const dismissPromotion = ( id ) => {
	if ( isDismissed ) {
		return;
	}
	isDismissed = true;
	notify();

	apiFetch( {
		path: '/presto-player/v1/promotion/dismiss',
		method: 'POST',
		data: { id },
	} ).catch( () => {
		// Not saved: show the promotion again so the user can retry.
		isDismissed = false;
		notify();
	} );
};

const HOUR_IN_MS = 60 * MINUTE_IN_MS;
const DAY_IN_MS = 24 * HOUR_IN_MS;

/**
 * Format the time left until the promotion ends, e.g. "20d 16h" or "5h 12m".
 *
 * @param {number} ms Milliseconds left.
 * @return {string} Time left.
 */
export const formatTimeLeft = ( ms ) => {
	const days = Math.floor( ms / DAY_IN_MS );
	const hours = Math.floor( ( ms % DAY_IN_MS ) / HOUR_IN_MS );

	if ( days > 0 ) {
		/* translators: 1: days, 2: hours. */
		return sprintf( __( '%1$dd %2$dh', 'presto-player' ), days, hours );
	}

	const minutes = Math.floor( ( ms % HOUR_IN_MS ) / MINUTE_IN_MS );
	/* translators: 1: hours, 2: minutes. */
	return sprintf( __( '%1$dh %2$dm', 'presto-player' ), hours, minutes );
};

/**
 * Read one slot of the live promotion.
 *
 * The payload is `window.prestoPlayer.promotion`, already filtered on the
 * server by date window, audience, capability and dismissal. The end time is
 * re-checked every minute so the promotion also leaves a tab left open past
 * the end of the campaign.
 *
 * @param {string} slot `top_bar` or `upgrade_card`.
 * @return {{content: Object|null, endsAt: number, now: number, dismiss: Function}} Slot state.
 */
const usePromotion = ( slot ) => {
	const promotion = window.prestoPlayer?.promotion || null;
	const dismissed = useSyncExternalStore( subscribe, getDismissed );
	const endsAt = ( promotion?.endsAt || 0 ) * 1000;
	const current = useSyncExternalStore( subscribe, getNow );

	const content = promotion?.slots?.[ slot ] || null;
	const isLive = !! content && ! dismissed && current <= endsAt;

	return {
		content: isLive ? content : null,
		endsAt,
		now: current,
		dismiss: () => promotion?.id && dismissPromotion( promotion.id ),
	};
};

export default usePromotion;
