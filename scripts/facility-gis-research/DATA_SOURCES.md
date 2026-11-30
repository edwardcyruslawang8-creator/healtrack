# GIS Mapping — Government Healthcare Facility Research

Research pass for the 19 government healthcare facilities named in the
GIS Mapping enhancement request. Coordinates in decimal degrees,
WGS 84 (EPSG:4326), from OpenStreetMap/Nominatim (`nominatim.openstreetmap.org`)
unless noted, cross-checked against the City of Lipa's own pages
(`lipa.gov.ph/health-services/`, `lipa.gov.ph/community-institutions/`)
where possible. Verified 2026-11-30.

**No coordinate here was estimated, guessed, or substituted with a
barangay centroid.** Every "Verified" row below is backed by an actual
mapped OpenStreetMap feature (a real building/POI, not an address
geocode) for that specific facility. Everything else is listed
"Pending" — not plotted on the map.

## Verified — plotted on the GIS map

| # | Facility | Classification | Barangay | Lat | Lng | Source |
|---|---|---|---|---|---|---|
| 1 | North Super Health Center | Super Health Center (Primary) | Marauoy | 13.9572279 | 121.1646223 | Already in system — confirmed on-site, cross-checked against OSM's "Lipa City Hall" (same compound): [Nominatim](https://nominatim.openstreetmap.org/search?q=Lipa%20City%20Hall) |
| 2 | Lipa City Hospital System I (Ospital ng Lipa) | Government Hospital | Balintawak | 13.9570636 | 121.1622586 | Two independent OSM features (way 409054174 + node 12659499127), address matches [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/)'s "347 Balintawak Road" |
| 3 | Lipa City Hospital System II (formerly District Hospital, Granja) | Government Hospital | Poblacion Barangay 7 | 13.9334562 | 121.1591627 | OSM way 670419488 ("Lipa City District Hospital", J.P. Laurel Street), barangay matches the official page |
| 4 | Fernando Air Base Hospital | Government Hospital — **restricted** (inside a Philippine Air Force base; civilian/public access restricted) | Barangay 12 | 13.9468882 | 121.1271911 | Two independent OSM features (way 958589477 + node 12679780157), cross-checked against [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/)'s photo + phone (043) 784-9999 |
| 5 | Barangay Marawoy Health Center | Barangay Health Station | Marawoy | 13.9694135 | 121.1579584 | OSM node 12961192411 |
| 6 | Lipa Animal Bite Center / Social Hygiene Clinic | Animal Bite Treatment Center + HIV & Social Hygiene Facility (combined — see note) | Marauoy | 13.9573064 | 121.1639104 | OSM way 719554031, ~80m from Lipa City Hall |

**Note on #6**: OpenStreetMap maps this as a single combined
"Lipa Animal Bite Center/Social Hygiene Clinic", ~80m from Lipa City
Hall. This appears to satisfy both the request's "Lipa City Animal
Bite Center" (Marawoy) and "Klinika Lipa – Primary HIV Care Facility"
(stated location: "Lipa City Hall Compound, Marawoy") items as the
same building or an immediately adjacent one — no second, separately
mapped "Klinika Lipa" location was found. Plotted once, classified
under both services, rather than guessing a second coordinate to
force two separate markers.

## Pending verification — NOT plotted

No credible source gave a building-level coordinate for these. Per
the request's own instruction, they are listed here rather than
plotted inaccurately.

| Facility | What's confirmed | What's missing |
|---|---|---|
| Lipa City Hospital System III (Dialysis Center) | Exists, in Barangay Marawoy, per [lipa.gov.ph/community-institutions](https://lipa.gov.ph/community-institutions/) | No address/building-level coordinate found |
| Lipa City TB-DOTS Center (iDOTS) | A "TB-DOTS Center" heading and a "TB DOTS clinic" service both appear on the official city pages | No address or coordinate given on either page |
| Urban District Health Center ("Dr. Santiago D. Lacdao Memorial Health Center"?) | "Lipa City Health Office – Urban District Health Center" is named as a real service office on [lipa.gov.ph/health-services](https://lipa.gov.ph/health-services/) | Whether "Lacdao" is this facility's building name, its exact C.M. Recto Avenue address, and its coordinates are all unconfirmed |
| South District Health Center | Named on the official city page; a real Google-mapped place exists (found via a Waze link carrying a real Google Place ID, `ChIJkcjGY0oTvTMR4YCUU2we488`) | The place ID could not be resolved to a coordinate without Google Maps API access |
| East District Health Center / Station | Named on the official city page (as both a "Health Station"/BHS and a "Health Center"/RHU for the East district) | No address or coordinate found |
| West District Health Center (Lipa City Main Health Center) | Named on the official city page; DOH Health Facility Code `DOH000000000002521`; barangay Banaybanay (PSGC 41014010); a real Google Place ID exists (`ChIJT5400jNtvTMRT4vEAeTXXkw`) | No building-level coordinate; the only address on file is barangay-level only |
| Super Health Center – Paninsingin | Unconfirmed. News coverage confirms 3 Super Health Centers were funded/groundbroken in Lipa City in Nov 2023, but names no locations | Existence at Paninsingin specifically, address, coordinates |
| Barangay Sabang Health Center | Barangay confirmed to exist; may be the same facility as "East District Health Center/Station" above, or a distinct barangay-level station | Not separately confirmed from the East District facility; no coordinate |
| Barangay 7 Health Station | Barangay (Poblacion Barangay 7) confirmed to exist, already home to Hospital System II | No separate health-station address/coordinate found |
| Barangay Inosloban Health Center | Barangay confirmed to exist | A Nominatim search for this returned the Marawoy health center (#5 above) under conflicting OSM address tags (quarter=Inosloban, village=Pusil) — ambiguous, not treated as a confirmed separate facility |
| Antipolo del Norte Barangay Health Station | The barangay itself is mapped (OSM node 3437329209) | Only a barangay centroid, not a building — explicitly excluded per the "no barangay centroids as substitutes" rule |

## A finding worth flagging: "North District Health Center"

The request asked to verify whether "North Super Health Center" and
"North District Health Center" are the same facility or separate
ones. **Neither of the two official City of Lipa pages found
(`health-services`, `community-institutions`) names a "North District
Health Center" at all** — only Urban, East, West, and South District
Health Centers appear under "Lipa City Health Office." The most
likely explanation is that North Super Health Center (a newer
DOH-grade facility) is what now covers the north district, rather
than there being two separate North-district facilities. No second
"North" facility was added to avoid fabricating one that may not
exist.

## Existing "Talisay Healthcare Facility" review

Already in the system (`facilities/talisay-healthcare-facility`,
`isIntegrated: false`), added through the real admin "Add Facility"
map-picker flow (not a placeholder/test script) — its coordinates
(13.9684862, 121.2042760) land on a real residential road inside
Barangay Talisay per an OSM reverse-geocode, consistent with its own
stored address text. It isn't one of the 19 facilities researched
above, so its classification/ownership/services couldn't be
independently verified against an official source — kept as-is,
tagged `verificationStatus: 'unverified'` rather than guessing its
details or removing a legitimate existing record.
