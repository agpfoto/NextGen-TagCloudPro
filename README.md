# NGG TagCloud Pro

A standalone WordPress plugin that adds a **NextGEN Pro TagCloud** display type to [NextGEN Gallery Pro](https://www.imagely.com/wordpress-gallery-plugin/nextgen-gallery-pro/) (NGG 4.2+).

The display type pre-populates a gallery with images that match a set of **required tags**, then lets visitors narrow results by clicking related-tag filter buttons. On pages whose URL contains `tagsearch` a full text-search form is also shown.

---

## Requirements

| Requirement | Version |
|---|---|
| WordPress | 6.0+ |
| PHP | 8.0+ |
| NextGEN Gallery | 4.2+ |
| NextGEN Gallery Pro | 4.2+ |

---

## Installation

1. Upload the `ngg-tagcloud-pro` folder to `/wp-content/plugins/`.
2. Activate **NGG TagCloud Pro** via **Plugins → Installed Plugins**.
   *(NextGEN Gallery and NextGEN Gallery Pro must already be active.)*
3. The **NextGEN Pro TagCloud** display type will appear in the NGG shortcode builder immediately.

> **No core file edits are needed.** This plugin is fully standalone and will survive NGG / NGG Pro updates.

---

## Usage

### Shortcode

```
[ngg source="tags" container_ids="..." display_type="nextgen-pro-tagcloud" required_container_ids="landscape,blue ocean"]
```

### Settings (in the NGG shortcode builder)

| Setting | Description |
|---|---|
| **Required tags** | Comma-separated list of tag names. An image must carry **all** of these tags to appear by default. Multi-word names are supported: `"blue ocean,coastal scenery"`. |
| **Max tag filter buttons (desktop)** | Maximum number of related-tag buttons on desktop (sorted by usage count, displayed A-Z). |
| **Max tag filter buttons (mobile)** | Same limit when `wp_is_mobile()` is true. |
| *(all Search settings)* | All NGG Pro Search display type settings are inherited and fully functional. |

### Display modes

| Page URL contains `tagsearch`? | What is shown |
|---|---|
| No | Tag-filter button strip + gallery |
| Yes | Full text-search form + tag-filter buttons + gallery |

Tag-filter button links include `#proTagSearch` so the page scrolls to the form after a filter is applied.

### Filters / hooks

```php
// Exclude certain tags from the related-tag button strip
add_filter( 'ngg_pro_tagcloud_excluded_tags', function( $tags ) {
    $tags[] = 'uncategorized';
    return $tags;
});

// Modify the default settings for new shortcodes
add_filter( 'ngg_pro_tagcloud_default_settings', function( $settings ) {
    $settings['related_tag_maxcount'] = 30;
    return $settings;
});
```

---

## Migrating from the NGG 3.x patch

If you previously used the `ngg-tagcloud-patch-v4` file-replacement approach:

1. **Restore the original NGG Pro files** (`Manager.php`, `Bootloader.php`, `module.pro_displaytype_admin.php`, `package.module.pro_displaytype_admin.php`) from a clean copy of NGG Pro. Do **not** keep any modified versions.
2. Install and activate this plugin.
3. Existing shortcodes using `display_type="nextgen-pro-tagcloud"` will continue to work without any changes.

---

## File structure

```
ngg-tagcloud-pro/
├── ngg-tagcloud-pro.php          Plugin header and bootstrap
├── includes/
│   ├── class-display-type.php   TagCloud display type controller
│   └── class-admin-form.php     Admin settings form adapter
├── templates/
│   ├── default.php              Tag-filter buttons + gallery (normal pages)
│   └── searchdefault.php        Search form + buttons + gallery (tagsearch pages)
└── static/
    ├── preview.png              Thumbnail shown in NGG display type picker
    ├── style.css                Frontend styles
    ├── style.min.css            Minified frontend styles
    ├── search.js                Form-submit redirect script
    └── search.min.js            Minified version
```

---

## Changelog

### 1.0.0
- Initial standalone release.
- Full NGG 4.2 compatibility.
- No NGG core file modifications required.
- All original TagCloud features preserved:
  - `required_container_ids` pre-fill
  - Related-tag filter buttons with add/remove/clear semantics
  - Desktop + mobile tag button limits
  - Full text-search form on `tagsearch` pages
  - Cache integration with NGG's transient system
  - Flush on all NGG image/gallery/tag mutation hooks

---

## License

GPL-2.0-or-later — see https://www.gnu.org/licenses/gpl-2.0.html
