/* global describe, it, expect, jest, beforeEach */

const mockApiFetch = jest.fn();

jest.mock( '@wordpress/api-fetch', () => mockApiFetch, { virtual: true } );
jest.mock(
	'@wordpress/url',
	() => ( {
		addQueryArgs: ( path, args ) =>
			`${ path }?${ new URLSearchParams( args ).toString() }`,
	} ),
	{ virtual: true }
);
jest.mock(
	'@Global/constants/api',
	() => ( {
		POST_SEO_DATA_URL: '/surerank/v1/post/seo-settings',
		TERM_SEO_DATA_URL: '/surerank/v1/term/seo-settings',
		USER_SEO_DATA_URL: '/surerank/v1/user/seo-settings',
	} ),
	{ virtual: true }
);
jest.mock( '@/functions/utils', () => ( { isCurrentPage: () => false } ), {
	virtual: true,
} );

const { fetchMetaSettings } = require( './api' );

describe( 'fetchMetaSettings', () => {
	beforeEach( () => {
		mockApiFetch.mockReset();
		mockApiFetch.mockResolvedValue( { success: true, data: {} } );
	} );

	it.each( [
		[ 'post', { post_id: 12, post_type: 'post' }, '/post/' ],
		[
			'term',
			{ term_id: 7, post_type: 'category', is_taxonomy: true },
			'/term/',
		],
		[ 'user', { user_id: 3, is_user: true }, '/user/' ],
	] )(
		'reads %s SEO settings past the browser cache',
		async ( _type, popup, route ) => {
			global.surerank_seo_popup = popup;

			await fetchMetaSettings();

			expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
			const [ options ] = mockApiFetch.mock.calls[ 0 ];
			expect( options.path ).toContain( route );
			expect( options.method ).toBe( 'GET' );
			expect( options.cache ).toBe( 'no-store' );
		}
	);
} );
