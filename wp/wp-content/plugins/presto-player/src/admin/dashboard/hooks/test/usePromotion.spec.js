import { formatTimeLeft } from '../usePromotion';

const MINUTE = 60 * 1000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

describe( 'formatTimeLeft', () => {
	it( 'shows days and hours when a day or more is left', () => {
		expect( formatTimeLeft( 20 * DAY + 16 * HOUR + 5 * MINUTE ) ).toBe(
			'20d 16h'
		);
	} );

	it( 'shows hours and minutes when under a day is left', () => {
		expect( formatTimeLeft( 5 * HOUR + 12 * MINUTE ) ).toBe( '5h 12m' );
	} );
} );
