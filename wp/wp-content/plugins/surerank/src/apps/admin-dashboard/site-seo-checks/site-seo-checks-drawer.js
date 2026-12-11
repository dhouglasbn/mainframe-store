import { Drawer } from '@bsf/force-ui';
import { __ } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import { useSuspenseSiteSeoAnalysis } from './site-seo-checks-main';
import { CheckHeader, CheckOverview } from './site-seo-checks-drawer-content';

const SCREENS = applyFilters(
	'surerank-pro.dashboard.site-seo-checks-screens',
	{
		overview: {
			title: __( 'Site Analysis', 'surerank' ),
			component: CheckOverview,
		},
	}
);

const SiteSeoChecksDrawer = () => {
	// Using suspense version inside Suspense boundary
	const [
		{ open, selectedItem = {}, currentScreen = 'overview' },
		dispatch,
	] = useSuspenseSiteSeoAnalysis();

	const handleSetDrawerOpen = ( value ) => {
		const resetState = {
			selectedItem: null,
			currentScreen: 'overview',
		};
		dispatch( {
			open: value,
			...( ! value ? resetState : {} ),
		} );
	};

	const handleBack = () => {
		dispatch( {
			currentScreen: 'overview',
		} );
	};

	// Get the current screen configuration
	const currentScreenConfig = SCREENS[ currentScreen ] || SCREENS.overview;
	const CurrentScreenComponent = currentScreenConfig.component;
	const showBack = currentScreen !== 'overview';

	return (
		<Drawer
			exitOnEsc
			position="right"
			scrollLock
			setOpen={ handleSetDrawerOpen }
			open={ open }
			className="z-999999"
			exitOnClickOutside
		>
			<Drawer.Panel>
				<Drawer.Header>
					<CheckHeader
						selectedItem={ selectedItem }
						showBack={ showBack }
						onBackClick={ handleBack }
						{ ...( selectedItem?.heading && {
							title: selectedItem.heading,
						} ) }
					/>
				</Drawer.Header>
				<Drawer.Body className="overflow-x-hidden space-y-3">
					<CurrentScreenComponent selectedItem={ selectedItem } />
				</Drawer.Body>
			</Drawer.Panel>
			<Drawer.Backdrop />
		</Drawer>
	);
};

export default SiteSeoChecksDrawer;
