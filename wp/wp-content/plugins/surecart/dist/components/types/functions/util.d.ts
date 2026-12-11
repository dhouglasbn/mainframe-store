export declare function pick(o: object, ...props: any[]): any;
export declare function deepEqual(o1: any, o2: any): any;
export declare function closestElement(selector: any, base: any): any;
export declare function findElements(selector: any, base: any): any;
export declare const capitalize: (s: any) => any;
export declare const isValidURL: (str: any) => boolean;
export declare const getValueFromUrl: (key: string) => string;
/** Get an id from the url, ignoring anything that is not a SureCart id so it can't smuggle a query string into a REST path. */
export declare const getIdFromUrl: (key: string) => string;
/**
 * apiFetch middleware. Reject a SureCart path carrying `rest_route` or `_method`: no request of
 * ours sends them, and an id smuggled in from the URL could use them to re-route the request or
 * switch its method. Keys are normalised roughly as PHP does (leading spaces dropped, space `.` `[`
 * become `_`) and matched by prefix, so NUL, array and mangled variants are caught too.
 * Other namespaces pass through, since this can sit on the global wp.apiFetch.
 * Only `path` is checked: nothing builds a `url` request from an id.
 */
export declare const rejectRoutingArgs: (options: any, next: any) => any;
export declare const sortByArray: (item: any, key: any, orderArray: any) => any;
export declare const getVariantFromValues: ({ variants, values }: {
    variants: any;
    values: any;
}) => any;
/** WP_Error from apiFetch puts the upstream HTTP status under `data.status`. */
export declare const isRateLimited: (error: any) => boolean;
export declare const isInRange: (value: any, price: any) => boolean;
