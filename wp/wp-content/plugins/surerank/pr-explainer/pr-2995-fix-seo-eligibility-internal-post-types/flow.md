# Execution Flow

## Before this PR

### Admin SEO UI

`admin_enqueue_scripts` or meta-box registration
→ `Seo_Popup::should_enqueue_scripts()` / `Seo_Bar::display_metabox()`
→ local explicit exclusion array
→ SureRank editor UI and assets can load for a non-public, non-queryable internal post type

### Save-triggered analyzer

`wp_after_insert_post`
→ `PostAnalyzer::save_post()`
→ local `public` check plus an exclusion filter with an empty default
→ `PostAnalyzer::run_checks()`
→ render and analyze content
→ `Update::post_seo_checks()`

### Direct or API-triggered analyzer

`Post::run_checks()` or direct `surerank_run_post_seo_checks`
→ `PostAnalyzer::run_checks()`
→ no post-type eligibility guard
→ render and analyze content
→ `Update::post_seo_checks()`

### Cached analyzer REST response

`Analyzer::get_page_seo_checks()`
→ `Analyzer::get_post_checks_data()`
→ valid cache returned before analyzer execution
→ unsupported post types can retain and expose old page checks

## After this PR

### Canonical decision

post type name
→ `Helper::is_post_type_supported_for_seo()`
→ resolve `WP_Post_Type`
→ apply `surerank_excluded_post_types_from_seo_checks` with canonical defaults
→ reject explicit exclusions
→ support when `public || publicly_queryable`

### Admin SEO UI

`admin_enqueue_scripts` or meta-box registration
→ `Seo_Popup::should_enqueue_scripts()` / `Seo_Bar::display_metabox()`
→ `Helper::is_post_type_supported_for_seo()`
→ unsupported type stops before SureRank page-level editor assets or UI initialize

For Bricks, the same helper is used when a post type can be resolved. The prior permissive behavior remains only when the builder exposes no post context.

### Save-triggered analyzer

`wp_after_insert_post`
→ `PostAnalyzer::save_post()`
→ autosave/revision guard
→ `PostAnalyzer::run_checks()`
→ `Helper::is_post_type_supported_for_seo()`
→ unsupported type returns without analysis or persistence

### Direct or API-triggered analyzer

`Post::run_checks()`
→ `Helper::is_post_type_supported_for_seo()`
→ unsupported type returns `WP_Error`
→ supported type applies `surerank_run_post_seo_checks`
→ `PostAnalyzer::run_checks()` reasserts the invariant for direct filter callers
→ analysis and persistence only for supported types

### Cached analyzer REST response

`Analyzer::get_page_seo_checks()`
→ `Analyzer::get_post_checks_data()`
→ `Helper::is_post_type_supported_for_seo()` before cache validation
→ unsupported type returns `WP_Error` and is omitted
→ supported type can use cached or fresh checks

### SureRank Pro

Pro popup enqueue
→ Free `Seo_Popup::should_enqueue_scripts()`
→ Free canonical eligibility decision

Pro deletion notice screen check
→ Free `Seo_Bar::display_metabox()`
→ Free canonical eligibility decision
