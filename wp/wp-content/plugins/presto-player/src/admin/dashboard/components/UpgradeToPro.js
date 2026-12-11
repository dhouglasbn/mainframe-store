import { __ } from '@wordpress/i18n';
import { Button, Container, Text, Title } from '@bsf/force-ui';
import { Rocket, Sparkles } from 'lucide-react';
import { CHART_COLOR } from './charts';
import useUpgradeCTA from '../hooks/useUpgradeCTA';
import usePromotion, { formatTimeLeft } from '../hooks/usePromotion';
import { useHistory } from '../router/router';

/**
 * Promotion price box shown inside the card while a campaign is live
 * (see inc/Services/Promotion.php).
 *
 * @param {Object} props       Component props.
 * @param {Object} props.offer `upgrade_card` promotion slot.
 * @return {JSX.Element} The price box.
 */
const OfferPrice = ( { offer } ) => (
	<div className="box-border w-full flex flex-col gap-1 rounded-lg border border-solid border-border-subtle bg-background-secondary p-3">
		<div className="flex items-center justify-between gap-2">
			<span className="flex items-baseline gap-2">
				<span className="text-2xl font-bold text-text-primary">
					{ offer.price }
				</span>
				{ offer.regular_price && (
					<del className="text-sm text-text-tertiary">
						{ offer.regular_price }
					</del>
				) }
				{ offer.price_note && (
					<span className="text-sm text-text-secondary">
						{ offer.price_note }
					</span>
				) }
			</span>
			{ offer.savings && (
				<span className="shrink-0 rounded-full bg-promo-mint px-2 py-0.5 text-xs font-bold text-promo-mint-ink">
					{ offer.savings }
				</span>
			) }
		</div>
		{ ( offer.plan || offer.plan_details ) && (
			<div className="text-xs text-text-secondary leading-relaxed">
				{ offer.plan && (
					<span className="font-bold text-text-primary">{ offer.plan }</span>
				) }
				{ offer.plan && offer.plan_details && ' · ' }
				{ offer.plan_details }
			</div>
		) }
	</div>
);

const CheckIcon = () => (
	<svg
		width="14"
		height="14"
		viewBox="0 0 10.5833 7.6667"
		fill="none"
		xmlns="http://www.w3.org/2000/svg"
		className="shrink-0"
	>
		<path
			d="M9.95833 0.625L3.54167 7.04167L0.625 4.125"
			stroke={ CHART_COLOR }
			strokeWidth="1.25"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</svg>
);

/**
 * Upgrade-to-Pro card.
 *
 * @param {Object}                  props
 * @param {"vertical"|"horizontal"} [props.layout="vertical"] Layout mode.
 *                                                            "vertical"   — illustration on top, copy/features/CTA below. Suits narrow columns (≤ ~400px).
 *                                                            "horizontal" — illustration on the left, copy/features/CTA on the right. Suits wide surfaces (≥ ~640px).
 */
const UpgradeToPro = ( { layout = 'vertical' } ) => {
	const features = [
		__( 'Chapters & timestamps', 'presto-player' ),
		__( 'Overlays and CTAs', 'presto-player' ),
		__( 'Playlists', 'presto-player' ),
		__( 'Video popups', 'presto-player' ),
		__( 'Advanced playback', 'presto-player' ),
		__( 'Engagement insights', 'presto-player' ),
		__( 'AI Analytics Abilities', 'presto-player' ),
		__( 'Email capture', 'presto-player' ),
	];

	const history = useHistory();
	const { label, onClick, isPremium } = useUpgradeCTA( history );
	const { content: offer, endsAt, now } = usePromotion( 'upgrade_card' );

	if ( isPremium ) {
		return null;
	}

	const isHorizontal = layout === 'horizontal';

	const illustration = (
		<div
			className={ `relative ${
				offer ? 'rounded-lg bg-brand-background-50 p-2' : ''
			}` }
		>
			<img
				src={ window.prestoPlayer?.upgrade_image }
				alt={ __( 'Upgrade to Pro', 'presto-player' ) }
				className={
					isHorizontal
						? 'w-full h-full max-h-[180px] object-contain'
						: 'w-full h-[180px] object-contain'
				}
			/>
			{ offer?.ribbon && (
				<span className="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-promo-navy px-2.5 py-1 text-xs font-bold uppercase tracking-wider text-white">
					<Sparkles className="size-3 text-promo-gold" aria-hidden="true" />
					{ offer.ribbon }
				</span>
			) }
			{ offer?.discount_badge && (
				<span className="absolute right-3 top-3 flex size-16 rotate-12 items-center justify-center rounded-full bg-promo-green text-center text-sm font-extrabold leading-tight text-promo-ink">
					{ offer.discount_badge }
				</span>
			) }
		</div>
	);

	const content = (
		<Container className="gap-4" direction="column">
			<Container className="gap-3" direction="column">
				<Container.Item
					className="gap-2 capitalize font-semibold text-xs flex items-center leading-4"
					style={ { color: CHART_COLOR } }
				>
					<Rocket size={ 16 } />
					{ __( 'Unlock Premium Features', 'presto-player' ) }
				</Container.Item>

				<Container className="gap-1" direction="column">
					<Title
						tag="h2"
						title={ __(
							'Power up your videos with Presto Player Pro',
							'presto-player'
						) }
						size="sm"
						className="text-text-primary font-semibold text-lg leading-7"
					/>
					{ /* Dropped during a promotion to make room for the offer. */ }
					{ ! offer && (
						<Text
							size="sm"
							className="text-text-secondary text-sm font-normal leading-5"
						>
							{ __(
								'Engage viewers, grow your audience, and convert with powerful video tools — all in one place.',
								'presto-player'
							) }
						</Text>
					) }
				</Container>
			</Container>

			<Container
				containerType="grid"
				cols={ 2 }
				gapX="sm"
				gapY="xs"
				className="pb-1"
			>
				{ features.map( ( item, index ) => (
					<Container
						key={ index }
						direction="row"
						align="center"
						className="gap-2"
					>
						<CheckIcon />
						<Text
							size="sm"
							className="text-text-primary text-sm font-normal leading-5"
						>
							{ item }
						</Text>
					</Container>
				) ) }
			</Container>

			{ offer && <OfferPrice offer={ offer } /> }

			<Button
				className="w-full shadow-lg"
				size="md"
				variant="primary"
				onClick={
					offer
						? () =>
								window.open( offer.cta.url, '_blank', 'noopener,noreferrer' )
						: onClick
				}
			>
				{ offer ? offer.cta.label : label }
			</Button>

			{ offer?.countdown && (
				<div className="flex items-center justify-center gap-1.5 text-xs text-text-secondary">
					<span
						className="size-1.5 rounded-full bg-promo-green-dark"
						aria-hidden="true"
					/>
					{ offer.countdown }
					<span className="font-bold text-text-primary">
						{ formatTimeLeft( endsAt - now ) }
					</span>
				</div>
			) }
		</Container>
	);

	return (
		<div
			className="p-6 rounded-xl border border-solid border-transparent shadow-2xl overflow-clip"
			style={ {
				background:
					'linear-gradient(white, white) padding-box, linear-gradient(to bottom, #9A20F8, #3058E5) border-box',
			} }
		>
			{ isHorizontal ? (
				<Container direction="column" className="gap-4">
					{ content }
				</Container>
			) : (
				<Container className="gap-4" direction="column">
					{ illustration }
					{ content }
				</Container>
			) }
		</div>
	);
};

export default UpgradeToPro;
