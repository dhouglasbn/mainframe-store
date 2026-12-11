import { __ } from '@wordpress/i18n';
import { ArrowRight, X } from 'lucide-react';
import usePromotion from '../hooks/usePromotion';

const PART_TAGS = { strike: 'del' };

const PART_CLASSES = {
	plain: '',
	bold: 'font-bold',
	accent: 'font-bold text-promo-green',
	strike: 'line-through opacity-60',
};

/**
 * One scrolling segment: a list of styled text parts.
 *
 * @param {Object} props       Component props.
 * @param {Array}  props.parts Text parts `{ text, style }`.
 * @return {JSX.Element} The segment.
 */
const Segment = ( { parts } ) => (
	<span className="inline-flex items-center gap-1.5 whitespace-nowrap">
		{ parts.map( ( part, index ) => {
			const Tag = PART_TAGS[ part.style ] || 'span';
			return (
				<Tag key={ index } className={ PART_CLASSES[ part.style ] || '' }>
					{ part.text }
				</Tag>
			);
		} ) }
	</span>
);

/**
 * One full run of the segments, separated by a star. Rendered twice so the
 * marquee loops without a gap; with reduced motion the copy is dropped and the
 * single run scrolls by hand instead.
 *
 * @param {Object}  props        Component props.
 * @param {Array}   props.items  Segments.
 * @param {boolean} props.hidden Hide this copy from assistive tech.
 * @return {JSX.Element} The run.
 */
const Run = ( { items, hidden = false } ) => (
	<div
		className={ `flex shrink-0 items-center gap-6 pr-6 ${
			hidden ? 'motion-reduce:hidden' : ''
		}` }
		aria-hidden={ hidden || undefined }
	>
		{ items.map( ( parts, index ) => (
			<span key={ index } className="inline-flex items-center gap-6">
				<Segment parts={ parts } />
				<span className="text-promo-green" aria-hidden="true">
					✦
				</span>
			</span>
		) ) }
	</div>
);

/**
 * Promotion top bar: a slim moving text bar above the dashboard navbar, shown
 * while a campaign is live (see inc/Services/Promotion.php). Dismissible per
 * user.
 *
 * @return {JSX.Element|null} The bar, or nothing.
 */
const PromoBar = () => {
	const { content, dismiss } = usePromotion( 'top_bar' );

	if ( ! content ) {
		return null;
	}

	return (
		<section
			className="group relative flex items-center gap-3 bg-promo-navy px-4 py-2 text-sm text-white"
			aria-label={ __( 'Promotion', 'presto-player' ) }
		>
			{ content.badge && (
				<span className="hidden sm:inline-flex shrink-0 items-center gap-1.5 rounded-full border border-solid border-promo-green px-2.5 py-0.5 text-xs font-bold uppercase tracking-wider text-promo-green">
					<span className="size-1.5 rounded-full bg-promo-green" />
					{ content.badge }
				</span>
			) }

			<div className="relative min-w-0 flex-1 overflow-hidden motion-reduce:overflow-x-auto [mask-image:linear-gradient(to_right,transparent,#000_24px,#000_calc(100%-24px),transparent)]">
				<div className="flex w-max animate-pp-marquee group-hover:[animation-play-state:paused] group-focus-within:[animation-play-state:paused] motion-reduce:animate-none">
					<Run items={ content.items } />
					<Run items={ content.items } hidden />
				</div>
			</div>

			<a
				href={ content.cta.url }
				target="_blank"
				rel="noopener noreferrer"
				className="inline-flex shrink-0 items-center gap-1 rounded-md bg-promo-green px-3 py-1.5 text-sm font-bold text-promo-ink no-underline hover:bg-promo-green-light hover:text-promo-ink focus:text-promo-ink"
			>
				{ content.cta.label }
				<ArrowRight className="size-4" aria-hidden="true" />
			</a>

			<button
				type="button"
				onClick={ dismiss }
				className="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-md border border-solid border-white/30 bg-transparent px-2 py-1.5 text-sm font-semibold text-white hover:bg-white/10"
				aria-label={ __( 'Dismiss promotion', 'presto-player' ) }
			>
				<X className="size-4" aria-hidden="true" />
				<span className="hidden md:inline">
					{ __( 'Dismiss', 'presto-player' ) }
				</span>
			</button>
		</section>
	);
};

export default PromoBar;
