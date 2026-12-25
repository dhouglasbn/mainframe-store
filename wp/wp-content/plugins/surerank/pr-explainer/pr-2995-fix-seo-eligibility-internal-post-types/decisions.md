# Decisions

## Centralize post-type SEO eligibility in `Helper`

Use `SureRank\Inc\Functions\Helper::is_post_type_supported_for_seo()` as the single semantic decision for post-level SEO support. `Helper` already contains stateless post-type utilities and is available to the admin, analyzer, and API layers without creating a new service or product-specific integration.

`Seo_Bar::display_metabox()` remains the existing compatibility-facing facade for UI callers. Its post branch delegates to the helper, while its taxonomy and user behavior remains unchanged.

## Preserve the exclusion filter as an exclusion list

Keep `surerank_excluded_post_types_from_seo_checks` and its current defaults:

- `elementor_library`
- `sureforms_form`
- `astra-advanced-hook`

Integrations can continue adding or removing names from the filtered array. The filter is not converted into a boolean eligibility filter or a positive override for structurally internal post types.

## Use a conservative structural rule

A registered post type is supported when it is not explicitly excluded and either `public` or `publicly_queryable` is true. It is unsupported only when both flags are false.

This intentionally preserves WordPress Pages and public custom post types that set `publicly_queryable` to false. It also supports unusual queryable post types whose broader `public` flag is false. `is_post_type_viewable()` is not used because WordPress applies stricter custom-post-type behavior based primarily on `publicly_queryable`.

Unknown post types fail closed. The result is not cached because post types and exclusion filters can change during a request.

## Enforce the analyzer invariant at its execution boundary

Guard `PostAnalyzer::run_checks()` before it loads metadata, renders content, applies analyzer filters, parses markup, or writes results. This is the only boundary shared by save hooks and direct `surerank_run_post_seo_checks` calls.

`PostAnalyzer::save_post()` intentionally delegates directly to that guarded boundary after its autosave/revision checks. Repeating the same eligibility check in `save_post()` would not prevent any additional work or side effect and could allow the two paths to drift again.

When the low-level analyzer callback skips an unsupported type, return an empty array to preserve its existing array contract and avoid persistence. API callers receive a specific `WP_Error` from `Post::run_checks()` before the filter chain is invoked.

## Guard cached API reads separately

`Analyzer::get_post_checks_data()` must apply the canonical decision before returning cached data. The analyzer execution guard cannot protect a request that returns an old cache without running the analyzer.

Authorization remains separate from eligibility. `Post::can_manage_post_seo()` is not changed.

## Preserve builder compatibility

For Bricks, resolve the post type from the current screen or current post when possible and apply the canonical decision. If Bricks has no resolvable post context, preserve the existing permissive behavior rather than breaking its editor initialization.

The frontend singular popup context also consumes the canonical decision after resolving the post type.

## Keep Pro dependent on an existing Free facade

SureRank Pro's popup already delegates to Free's `Seo_Popup::should_enqueue_scripts()` and needs no separate eligibility implementation. Pro's deletion notice should call Free's existing public `Seo_Bar::display_metabox()` method instead of applying its own exclusion defaults.

Using the existing facade preserves compatibility with older supported Free versions that do not yet contain the new helper method.

## Keep CI title validation aligned with repository policy

The PR title uses the repository's required `#<issue> - <description>` format so the title-check workflow can validate it without a bypass label. This keeps the CI fix limited to the implementation and its regression coverage.
