# GIS Mapping — Healthcare Facility Enhancement, Implementation Report

## Summary

| Metric | Count |
|---|---|
| Facilities researched (from the request's list of 19) | 19 |
| Facilities successfully verified (building-level coordinate from a real source) | 5 new + 2 pre-existing = 7 total plotted |
| Facilities pending verification (named/confirmed to exist, but no verifiable coordinate found) | 11 |
| Facilities found to likely not exist as separately named ("North District Health Center") | 1 |
| Existing facility records updated (metadata backfill only) | 2 (North Super Health Center, Talisay Healthcare Facility) |
| Database changes | 7 `facilities` docs (5 created, 2 updated) + 7 matching `audit_logs` entries |
| Duplicate facilities identified | 0 created — one real OSM feature ("Lipa Animal Bite Center/Social Hygiene Clinic") appears to satisfy two of the request's 19 line items (see below), plotted once |

## Facility verification table

| Facility Name | Classification | Barangay | Latitude | Longitude | Source | Status |
|---|---|---|---|---|---|---|
| North Super Health Center | Super Health Center (Primary) | Marauoy | 13.9572279 | 121.1646223 | On-site confirmation; cross-checked vs. OSM "Lipa City Hall" | Verified (pre-existing) |
| Lipa City Hospital System I (Ospital ng Lipa) | Government Hospital | Balintawak | 13.9570636 | 121.1622586 | [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/); OSM way 409054174 / node 12659499127 | Verified |
| Lipa City Hospital System II (formerly District Hospital, Granja) | Government Hospital | Poblacion Barangay 7 | 13.9334562 | 121.1591627 | [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/); OSM way 670419488 | Verified |
| Fernando Air Base Hospital | Government Hospital (restricted — military base) | Barangay 12 | 13.9468882 | 121.1271911 | [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/); OSM way 958589477 / node 12679780157 | Verified |
| Barangay Marawoy Health Center | Barangay Health Station | Marawoy | 13.9694135 | 121.1579584 | OSM node 12961192411 | Verified |
| Lipa Animal Bite Center / Social Hygiene Clinic | Animal Bite Treatment Center + HIV & Social Hygiene Facility | Marauoy | 13.9573064 | 121.1639104 | OSM way 719554031 | Verified — see note below |
| Talisay Healthcare Facility | Unverified (outside the researched 19) | Talisay | 13.9684862 | 121.2042760 | Pre-existing real admin-added record; OSM reverse-geocode confirms a plausible residential-road location | Unverified, kept as-is |

**Note on the combined marker**: OpenStreetMap maps "Lipa Animal Bite Center/Social Hygiene Clinic" as one facility, ~80m from Lipa City Hall. This appears to be the same building (or an immediately adjacent one) as both the request's "Lipa City Animal Bite Center" (stated location: Marawoy) and "Klinika Lipa – Primary HIV Care Facility" (stated location: Lipa City Hall Compound, Marawoy). No second coordinate was invented to force two separate markers — see `DATA_SOURCES.md` for the full reasoning.

## Pending verification (not plotted)

Full detail with what's confirmed vs. missing for each is in `DATA_SOURCES.md`. In short: **Lipa City Hospital System III (Dialysis Center)**, **TB-DOTS Center (iDOTS)**, **Urban District Health Center / "Dr. Santiago D. Lacdao Memorial Health Center"**, **South/East/West District Health Centers**, **Super Health Center – Paninsingin**, **Barangay Sabang Health Center**, **Barangay 7 Health Station**, **Barangay Inosloban Health Center**, and **Antipolo del Norte Barangay Health Station** — each either has no address/coordinate published anywhere findable, or (for the three District Health Centers) a real Google-mapped place exists but its coordinate isn't resolvable without Google Maps API access. None were plotted using a barangay centroid or an estimate, per the request's own restriction.

**"North District Health Center"**: neither of the two official City of Lipa pages found names this facility at all — only Urban, East, West, and South District Health Centers are listed under "Lipa City Health Office." The most likely explanation is that North Super Health Center itself now covers what would have been the north district, rather than there being two separate north-area facilities. Reported as a finding rather than guessed at.

## Database changes

`scripts/facility-gis-research/`:
- `00-backup.php` — full JSON snapshot of the `facilities` collection before any write (`storage/facility_gis_backups/`, gitignored).
- `01-add-verified-facilities.php` — dry-run/`--apply`, idempotent (fixed-slug `setDocument`, safe to re-run). Created the 5 new facilities, backfilled metadata on the 2 existing ones, wrote 7 matching `audit_logs` entries (actor: the real "Edward" admin account, module "Facility Management").
- `DATA_SOURCES.md` — full citation table (verified + pending), written before any code change.

`includes/firestore/facilities.php`'s `hc_get_all_facilities_summary()` now also returns `isExternal`, `classification`, `ownership`, `barangay`, `location`, `services`, `contact`, `operatingHours`, `accessRestrictions`, `verificationStatus`, `sourceUrl` — null/absent on any facility not covered by the research pass. No change to the existing `patients`/`records`/`staff`/`dateAdded`/`status`/`isIntegrated` fields on any facility; `api/create-facility.php` (the real "Add Facility" admin flow) is untouched.

## GIS map / UI changes

- `assets/js/gis.js`: North Super Health Center keeps its original solid-maroon marker + permanent label (now gated on the new `isExternal: false` flag, falling back to its facility id for the no-data case). Every other, now-verified facility gets a smaller white/maroon-outline marker (`.facility-marker.external` in `assets/css/gis.css`), a name shown on hover only (not permanent, to avoid clutter now that there's more than one), a different icon per real classification (hospital/building/barangay-health-station/animal-bite icons — never a different color per type), and a richer click popup built from its own real fields only (classification, address, services/contact/hours when on file, an access-restriction notice for Fernando Air Base, an "unverified" notice for Talisay, and a "View Location" link to Google Maps by its real coordinates). The search box now also fuzzy-matches real facility names (checked before the existing barangay search, so barangay search is unaffected) — on a match it centers/zooms the map and opens that facility's popup.
- `patient/gis.php` + `admin/gis_mapping.php` (both share the same `assets/js/gis.js`/`window.GIS_FACILITIES`): search placeholder updated to "Search barangay, location, or healthcare facility"; a "Healthcare Facilities" group added to both the floating legend panel and the full-width bottom legend bar, using the same marker/icon styling shown on the map. Every other existing element (sidebar, disease-intensity legend, barangay boundaries/markers/choropleth, Health Trend chart, Summary/Top-5-Diseases/Seasonal-Patterns cards, date-range filter, chatbot) is untouched.

## What was deliberately NOT done

- No classification-based layer-visibility filter (show/hide "Government Hospitals only", etc.) — the request's own "if supported" qualifier, and this map has no existing layer-toggle mechanism to extend; adding one would be a bigger UI change than this pass's facility markers justify.
- No marker clustering — at the current 7-facility count (vs. hundreds), Leaflet's default per-marker rendering is already readable; `markercluster` would be a new dependency for a problem that doesn't yet exist here.
- No contact numbers/services/operating hours were invented for any facility where the official sources didn't state them — those fields are `null` and simply don't render in the popup, rather than showing a fabricated value.

## Testing performed

- **Geographical accuracy**: every plotted coordinate traced back to an actual OpenStreetMap building/POI feature (way or node), not an address geocode or barangay centroid; Fernando Air Base Hospital and Ospital ng Lipa each independently cross-checked by two separate OSM features converging on the same point.
- **Data pipeline**: confirmed via the live page's own rendered `window.GIS_FACILITIES` that all 7 facilities (with the full new field set) reach the frontend correctly.
- **UI/visual**: screenshotted both `patient/gis.php` (public) and `admin/gis_mapping.php` (admin role) after the change — new white/maroon-outline markers render at the correct real-world positions (near Talisay, near Balintawak, near Poblacion Barangay 7, near the Marawoy/City-Hall cluster), North Super Health Center's own marker/label unchanged, barangay shapes/labels/choropleth/case counts unchanged, search placeholder updated on both pages, no visible layout breakage.
- **Syntax**: `assets/js/gis.js` passes `node --check`; all touched PHP files pass `php -l`.
- Not separately tested in this pass: an actual click-to-open-popup screenshot (headless Chrome without a full browser-automation driver can't simulate a real click), and the search-by-facility-name path end-to-end in a real browser session (verified by code review of the shared `hcFuzzyFindBarangay()` matcher reused for facility names, not by an interactive test).

## Limitations

- 11 of the 19 requested facilities could not be plotted — no credible source gives their building-level coordinates (see the Pending table above and `DATA_SOURCES.md` for exactly what's missing for each). Resolving the remaining ones would need either Google Maps Platform API access (to resolve the two real Google Place IDs found for South/West District Health Centers) or a direct inquiry to the Lipa City Health Office for the others.
- "Dr. Santiago D. Lacdao Memorial Health Center" could not be confirmed as the same facility as "Urban District Health Center" or as a separate one — both names may refer to the same C.M. Recto Avenue location, but no source ties them together explicitly.
