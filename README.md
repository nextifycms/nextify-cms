# Nextify CMS Changelog

All notable changes to Nextify CMS are documented in this file.

## [Unreleased]

### Added
- Permission-checked Command Palette instructions for native settings, direct site messages, navigation and AI interpretation of supported actions across languages.
- Request-scoped developer command action registration with validation, permissions and confirmation.
- Active theme functions.php lifecycle for administration and frontend routing, with a shared native hook system.
- Opt-in responsive frontend post cards, grids, pagination, breadcrumbs, image helpers, template parts and theme support registry.
- Native theme asset enqueue helpers and developer API documentation.
- Shared inline Quick Edit for categories, tags, comments, user display names and media metadata.
- Authenticated, bidirectional General Connector site messaging with sender identity and durable administrator inboxes.
- Notification Center polling for incoming site messages, with server-backed read, unread and dismissal states.
- Shared native admin dialog, button and page-layout styling across all admin color themes.
- Native custom post type, custom field and taxonomy management.
- Centralized Settings API for core, plugins and themes.
- Advanced post scheduling controls in the Kalam editor.
- Expanded block and pattern library with modern responsive layouts.
- Native AI Connectors for text and image generation.
- AI integration with Kalam Editor and Media Library.
- Hybrid Command Palette with native commands and AI prompt support.
- Centralized Social Connectors and site-to-site Connector API.
- Granular import and export permissions for remote connections.
- Design Studio for site identity, styles and layout customization.
- Navigation Studio with drag-and-drop menu management.
- Centralized Notification Center with contextual action links.
- Automatic extension recovery and compatibility protection.
- Automatic plugin and theme metadata discovery in the Marketplace APIs.
- Native automatic updates for plugins and themes.
- Expanded multilingual and regional language support.
- Centralized SVG icon system.
- Dashboard Launchpad with administrative quick actions.

### Improved
- Connected-site messaging composer with recipient identity, responsive action controls and message length feedback.
- Unified post/page/custom content and other admin list Quick Edit surfaces.
- Active-extension registrations and published-content queries, without removing retained extension data.
- Local command suggestions without transmitting unfinished prompts to an AI provider.
- General Connector message delivery over HTTPS using reciprocal API keys and request signatures, with duplicate-delivery protection.
- Responsive alignment of theme, marketplace, settings and listing content with the native sidebar and admin page gutters.
- Shared modal surfaces, close controls, keyboard focus and compact action icon sizing.
- Remote import and connection credentials sent in headers, TLS verification retained and untrusted import option lists constrained to the native allowlist.
- Admin navigation, responsive layouts and theme-aware styling.
- Unified admin interface across core management and settings pages.
- Kalam Editor publishing, scheduling and block controls.
- Posts, pages and custom content management with list and grid views.
- Native category and tag management for custom content types.
- Frontend theme APIs, template hierarchy and loading performance.
- Custom post type permalink handling and admin page title resolution.
- Plugin and theme management interfaces.
- Marketplace extension details and installation workflows.
- Centralized admin routing and form submission handling.
- Notification positioning, dismissal and contextual navigation.
- Connector configuration and permission management.
- Native hooks and extension registration APIs.
- Administrative security and permission validation.
- Translation coverage across core interfaces.
- Core update API release metadata detection and package integrity checks.
- Fresh installation database schema and indexing.

### Fixed
- Legacy hook callback argument compatibility after centralizing the hook system.
- Partial admin toolbar rendering and blank screen failures from optional extension callbacks.
- Connector message inbox availability and early message routing independent of theme initialization.
- Oversized website/brand icons and expanding titles in mobile Design Studio.
- Sidebar update counts retained after the Updates screen reported no matching newer releases.
- Unknown settings instructions incorrectly handed to the Kalam content generator.
- Theme functions unavailable on native frontend requests and differing admin/frontend hook implementations.
- Theme and marketplace content spacing and inconsistent settings page width.
- Oversized install, update, compatibility, notification and popup close controls.
- List and grid view controls separated from Screen Options on mobile.
- Connection test incorrectly changing the saved peer URL without saving its corresponding API key.
- Kalam tag entry clearing submitted tag values.
- Admin title fallback for custom content types.
- Post scheduling timezone inconsistencies.
- Incorrect connector routes after saving settings.
- Incorrect Notification Center destination links.
- Repeated extension recovery notifications.
- Recovery notifications appearing outside the main content area.
- Command Palette displaying no matching commands for AI prompts.
- AI prompt transfer to Kalam Editor and Media Library.
- Duplicate form submissions after page refresh.
- Oversized Marketplace installation buttons and SVG icons.
- Oversized plugin and theme popup close controls.
- Text and button overflow in responsive admin cards.
- Screen Options positioning on mobile devices.
- Unnecessary Screen Options on settings pages.
- Responsive sidebar and content layout inconsistencies.
- Missing translation wrappers across administrative interfaces.

### Release verification
- Confirm integrated changes, database migrations, editor behavior, AI generation, connector permissions, two-site message delivery and inbox state, admin routing, notification links, extension compatibility and update installation on a staging site before publishing this release.
### Custom singular templates and shared workspace layout
- Active-theme template discovery, Kalam selection, transactional metadata persistence, autosave and private preview; published singular hierarchy uses the selected template first.
- Media Library uses shared admin palette and workspace gutters.
- Theme authors: add `Template Name: Feature Layout` and `Template Post Type: post, page, product` in a PHP comment in a root PHP file or a direct PHP file in templates/, post-templates/ or page-templates/. Omitted type defaults to page. IDs omit .php. Missing templates fall back to normal hierarchy.

### Page permalinks
- Pretty page URLs use root-level slugs independently of post structure; plain mode retains typed query URLs. Root page routes take precedence over post-name routes after registered archive routes. Kalam and permalink settings reflect this behavior.

## Canonical authentication route
- /login dispatches native handlers; legacy endpoints redirect with HTTP 307.
- Active theme Login template receives native authentication context.
- Runtime database and provider testing pending.
