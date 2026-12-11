import { render, screen } from '@testing-library/react';
import DashboardPromos from '../DashboardPromos';

jest.mock( '../../router/router', () => ( {
	useLocation: () => ( { params: {} } ),
} ) );

const CAPTURE_TITLE = /Presto Capture is here/;

const setup = ( ctx = {} ) => {
	window.prestoPlayer = {
		showCapturePromo: '1',
		...ctx,
	};
	render( <DashboardPromos /> );
};

describe( 'DashboardPromos: Capture promo', () => {
	beforeEach( () => window.localStorage.clear() );

	it( 'shows when PHP allows it and links out in a new tab', () => {
		setup();
		expect( screen.getByText( CAPTURE_TITLE ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /Learn more/ } )
		).toHaveAttribute( 'target', '_blank' );
	} );

	it( 'is hidden when PHP turns it off', () => {
		setup( { showCapturePromo: '' } );
		expect( screen.queryByText( CAPTURE_TITLE ) ).not.toBeInTheDocument();
	} );
} );
