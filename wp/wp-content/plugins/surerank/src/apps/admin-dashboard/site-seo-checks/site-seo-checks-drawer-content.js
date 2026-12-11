import { Drawer, Container, Badge, Button, Text } from '@bsf/force-ui';
import { Fragment, useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	getSeverityColor,
	getSeverityLabel,
} from '@GlobalComponents/seo-checks';
import SiteSeoChecksFixButton from './site-seo-checks-fix-button';
import { ArrowLeftIcon } from 'lucide-react';
import { cn, isURL, sanitizeHTML } from '@/functions/utils';
import { ImageGrid } from '@/global/components/check-card';

/*
 * The header and body of the Site SEO Checks drawer, kept apart from the
 * drawer itself so other check screens (Pro's Site GEO Checks) render the
 * same layout instead of a copy of it.
 */

/**
 * Checks if the given HTML string does NOT start with an <h6> tag.
 * @param {string} html - The HTML string to check.
 * @return {boolean} True if the string does not start with an <h6> tag, otherwise false.
 */
const shouldWrapInParagraph = ( html ) => {
	const trimmed = html.trim();
	// Regex to match opening <h6> tag, case-insensitive, possibly with attributes
	return ! /^<h6\b[^>]*>/i.test( trimmed );
};

/**
 * Drawer header: title, status badge, close button and the check message.
 *
 * @param {Object}   props              Component props.
 * @param {string}   props.title        Drawer title.
 * @param {Object}   props.selectedItem Check being shown.
 * @param {boolean}  props.showBack     Show a Back button instead of the badge.
 * @param {Function} props.onBackClick  Back button handler.
 * @param {Object}   props.badge        Optional { label, variant } for a status the severity helpers do not know.
 * @return {JSX.Element} The header.
 */
export const CheckHeader = ( {
	title = __( 'Site Analysis', 'surerank' ),
	selectedItem,
	showBack = false,
	onBackClick,
	badge,
} ) => {
	return (
		<>
			<Container justify="between">
				<Drawer.Title>{ title }</Drawer.Title>
				<div className="inline-flex items-center gap-2">
					{ showBack ? (
						<Button
							size="xs"
							icon={ <ArrowLeftIcon /> }
							iconPosition="left"
							variant="outline"
							onClick={ onBackClick }
						>
							{ __( 'Back', 'surerank' ) }
						</Button>
					) : (
						<Badge
							size="xs"
							label={
								badge?.label ??
								getSeverityLabel( selectedItem?.status )
							}
							variant={
								badge?.variant ??
								getSeverityColor( selectedItem?.status )
							}
						/>
					) }
					<Drawer.CloseButton />
				</div>
			</Container>
			{ ! showBack && (
				<Drawer.Description>
					{ selectedItem?.message }
				</Drawer.Description>
			) }
		</>
	);
};

/**
 * Drawer body: the check's description in a dashed box, then its fix button.
 *
 * @param {Object}      props              Component props.
 * @param {Object}      props.selectedItem Check being shown.
 * @param {JSX.Element} props.children     Optional extra sections shown inside the box, under the description.
 * @param {JSX.Element} props.action       Optional button replacing the Site SEO Checks fix button; false shows none.
 * @return {JSX.Element} The body.
 */
export const CheckOverview = ( { selectedItem, children, action } ) => {
	// Render the description as a list or paragraph
	const renderDescription = useCallback(
		( list, type = 'paragraph', isImage = false ) => {
			if ( ! list || ! list?.filter( Boolean )?.length ) {
				return;
			}

			if ( isImage && !! list?.filter( Boolean )?.length ) {
				return (
					<div className="my-4">
						<ImageGrid images={ list } />
					</div>
				);
			}
			if ( type === 'list' ) {
				const listContent = list.map( ( item ) => {
					if ( isURL( item ) ) {
						return (
							<li
								className="m-0 text-text-secondary text-sm mb-0.5"
								key={ item }
							>
								<Button
									className="no-underline hover:no-underline focus:[box-shadow:none] font-normal"
									variant="link"
									tag="a"
									href={ item }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ item }
								</Button>
							</li>
						);
					}
					return (
						<li
							className="m-0 text-text-secondary text-sm mb-0.5"
							key={ item }
							dangerouslySetInnerHTML={ {
								__html: sanitizeHTML( item ),
							} }
						/>
					);
				} );
				return (
					<ul className="my-0 ml-2 mr-0 text-text-secondary list-disc list-inside">
						{ listContent }
					</ul>
				);
			}

			if ( typeof list === 'string' && type === 'paragraph' ) {
				return (
					<p
						className="m-0 text-text-primary"
						dangerouslySetInnerHTML={ {
							__html: sanitizeHTML( list ),
						} }
					/>
				);
			}

			return (
				<div className="flex flex-col gap-y-2 pt-2 pb-2">
					{ list.map( ( item, idx ) => {
						if (
							typeof item === 'object' &&
							Array.isArray( item.list )
						) {
							const nextItem = list[ idx + 1 ];
							const isImgFlag =
								nextItem &&
								typeof nextItem === 'object' &&
								( nextItem?.img === true ||
									nextItem?.img === 'true' );

							const render = renderDescription(
								item.list,
								'list',
								isImgFlag
							);
							return !! render ? (
								<div key={ idx }>{ render }</div>
							) : (
								<Fragment key={ idx } />
							);
						}

						// Skip img flag objects from rendering they are handled in the image grid
						if ( typeof item === 'object' && item.img ) {
							return null;
						}

						const purifiedItem = sanitizeHTML( item );
						const itemClassName =
							'm-0 text-text-secondary text-sm font-normal [&_a]:no-underline [&_a]:ring-0';

						if ( shouldWrapInParagraph( purifiedItem ) ) {
							return (
								<p
									key={ idx }
									className={ itemClassName }
									dangerouslySetInnerHTML={ {
										__html: purifiedItem,
									} }
								/>
							);
						}

						return (
							<div
								key={ idx }
								className={ cn(
									itemClassName,
									'[&_h6]:mt-2.5'
								) }
								dangerouslySetInnerHTML={ {
									__html: purifiedItem,
								} }
							/>
						);
					} ) }
				</div>
			);
		},
		[]
	);

	return (
		<>
			<div className="px-2 space-y-0.5 w-full border border-border-subtle border-dashed rounded-md bg-background-secondary">
				{ renderDescription( selectedItem?.description ) || (
					<Text color="secondary" className="m-0">
						{ __(
							'No additional information to show.',
							'surerank'
						) }
					</Text>
				) }
				{ !! children && (
					<div className="flex flex-col gap-y-2 pb-2">
						{ children }
					</div>
				) }
			</div>
			{ /* Only show fix button if check hasn't passed */ }
			{ action ?? (
				<SiteSeoChecksFixButton
					selectedItem={ selectedItem }
					size="sm"
					showUpgradeButton
				/>
			) }
		</>
	);
};

/*
 * The Drawer these pieces were built against. A bundle that renders them
 * (Pro) must open them in this same Drawer: CheckHeader's close button and
 * title read the Drawer's context, which a second copy of Force UI does not
 * share, so Close did nothing and the dialog had no name.
 */
export { Drawer };
