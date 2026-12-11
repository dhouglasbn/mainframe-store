import { __ } from '@wordpress/i18n';
import { Button } from '@bsf/force-ui';

const UTM = 'utm_source=plugin&utm_medium=dashboard&utm_campaign=capture-promo';

const CAPTURE_URL = `https://prestoplayer.com/presto-capture/?${ UTM }`;
const CAPTURE_PRICING_URL = `https://prestoplayer.com/presto-capture/pricing/?${ UTM }`;

// Gated in PHP (Menu.php); wp_localize_script sends false as "".
export const isCapturePromoAvailable = () =>
	!! window.prestoPlayer?.showCapturePromo;

const NewTabHint = () => (
	<span className="sr-only">
		{ __( '(opens in a new tab)', 'presto-player' ) }
	</span>
);

export const CaptureCtas = ( {
	size,
	className = '',
	primaryClassName = '',
} ) => (
	<>
		<Button
			tag="a"
			href={ CAPTURE_URL }
			target="_blank"
			rel="noopener noreferrer"
			variant="outline"
			size={ size }
			className={ `whitespace-nowrap no-underline hover:no-underline ${ className }` }
		>
			{ __( 'Learn more', 'presto-player' ) }
			<span className="sr-only">
				{ __( 'about Presto Capture', 'presto-player' ) }
			</span>
			<NewTabHint />
		</Button>
		<Button
			tag="a"
			href={ CAPTURE_PRICING_URL }
			target="_blank"
			rel="noopener noreferrer"
			variant="primary"
			size={ size }
			className={ `whitespace-nowrap no-underline hover:no-underline hover:text-white focus:text-white ${ primaryClassName } ${ className }` }
		>
			{ __( 'Get Presto Capture', 'presto-player' ) }
			<NewTabHint />
		</Button>
	</>
);

export const CaptureLogo = (
	<svg
		width="20"
		height="20"
		viewBox="0 0 512 512"
		fill="none"
		xmlns="http://www.w3.org/2000/svg"
		aria-hidden="true"
	>
		<path d="M189.21 0V170.47L42.666 85.2348L189.21 0Z" fill="#4067EE" />
		<path
			d="M335.542 85.2348L188.998 170.47V0L335.542 85.2348Z"
			fill="#476EF9"
		/>
		<path
			d="M42.666 85.2402L189.21 170.476L42.666 255.71V85.2402Z"
			fill="#3058E5"
		/>
		<path
			d="M335.751 85.2402V254.215L189.207 168.98L335.751 85.2402Z"
			fill="#4067EE"
		/>
		<path
			d="M335.76 85.2402L482.304 170.476L335.76 255.71V85.2402Z"
			fill="#3058E5"
		/>
		<path
			d="M189.21 170.469V340.939L42.666 255.704L189.21 170.469Z"
			fill="#624AF6"
		/>
		<path
			d="M42.666 254.209L189.21 339.444L42.666 424.679V254.209Z"
			fill="#814AF7"
		/>
		<path
			d="M335.751 254.209V424.679L189.207 339.444L335.751 254.209Z"
			fill="#624AF6"
		/>
		<path
			d="M335.76 254.207L482.304 339.442L335.76 424.677V254.207Z"
			fill="#814AF7"
		/>
		<path
			d="M189.21 339.447V509.917L42.666 424.682L189.21 339.447Z"
			fill="#7C3AED"
		/>
		<path
			d="M188.996 339.447L335.541 424.683L188.996 509.917V339.447Z"
			fill="#814AF7"
		/>
	</svg>
);
