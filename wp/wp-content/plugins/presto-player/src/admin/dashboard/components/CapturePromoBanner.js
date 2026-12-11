import { __ } from '@wordpress/i18n';
import { BadgePercent, X } from 'lucide-react';
import { dismissPromo } from './PromoBanner';
import { CaptureCtas, CaptureLogo } from './capturePromo';

export const CAPTURE_PROMO_KEY = 'prestoPlayerCapturePromoDismissed';

/**
 * Presto Capture notice above the dashboard. Placement and gating live in
 * DashboardPromos.
 *
 * @param {Object}   props
 * @param {Function} props.onDismiss Called after the dismissal is stored.
 */
const CapturePromoBanner = ( { onDismiss } ) => {
	const dismiss = () => {
		dismissPromo( CAPTURE_PROMO_KEY );
		onDismiss();
	};

	return (
		// -mb-3 trims the dashboard's own top padding so the gap below matches the top.
		<div className="-mb-3 px-8 pt-5">
			<div className="relative flex flex-col gap-3 rounded-xl border border-solid border-brand-200 bg-brand-background-50 px-5 py-3 md:flex-row md:items-center md:gap-5">
				<span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-white shadow-sm [&>svg]:size-6">
					{ CaptureLogo }
				</span>

				<div className="flex min-w-0 flex-1 flex-col gap-0.5">
					<p className="m-0 flex items-center gap-2 text-base font-semibold leading-6 text-text-primary">
						{ __( 'Presto Capture is here', 'presto-player' ) }
						<span className="shrink-0 rounded-full bg-brand-primary-600 px-2 py-0.5 text-[10px] font-semibold uppercase leading-4 tracking-wide text-white">
							{ __( 'New', 'presto-player' ) }
						</span>
					</p>
					<p className="m-0 text-sm leading-5 text-text-secondary">
						{ __(
							'Let visitors record video, audio and screen share on your site. Works with SureCart, WooCommerce, SureForms and SureDash.',
							'presto-player'
						) }
					</p>
					<p className="m-0 flex items-center gap-1.5 text-sm font-semibold leading-5 text-brand-primary-600">
						<BadgePercent className="size-4 shrink-0" aria-hidden="true" />
						{ __(
							'Exciting launch offers are live. Grab Presto Capture at special launch pricing for a limited time.',
							'presto-player'
						) }
					</p>
				</div>

				<div className="flex shrink-0 flex-wrap items-center gap-3 md:mr-6">
					<CaptureCtas size="sm" />
				</div>

				<button
					type="button"
					onClick={ dismiss }
					aria-label={ __( 'Dismiss', 'presto-player' ) }
					className="absolute right-2 top-2 flex size-8 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent p-0 text-icon-secondary transition-colors duration-200 hover:bg-brand-background-hover-100 hover:text-icon-primary"
				>
					<X className="size-4" aria-hidden="true" />
				</button>
			</div>
		</div>
	);
};

export default CapturePromoBanner;
