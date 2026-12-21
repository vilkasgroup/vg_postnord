NEXT VERSION
========
After upgrading:
* Check the "PostNord Shipments" permissions in Advanced Parameters > Team > Permissions (see
  below)
* Delete var/logs/postnord.log and postnord-client.log, which are no longer written to: they can
  contain the API key and customer details. If postnord-client.log has "Network error occurred"
  entries, shoppers may have seen the API key in the pickup point search: replace it

Changes:
* Tested on PrestaShop 8.0.5, 8.2.9 and 9.0.0
* Security: the API key is sent to PostNord in a header instead of the URL, and is no longer
  shown to shoppers or written to logs when a request fails
* Security: every admin action checks the employee's "PostNord Shipments" permissions: view for
  the shipment list and fetched labels, add for creating bookings and fetching labels, edit for
  editing bookings. A denied action shows "Access denied.". Upgrading gives view, add and edit
  to the profiles with view permission on the module or on the tab; other profiles get none
* Security: the order confirmation page no longer shows another order's pickup point when
  id_order is changed in the link, and PostNord data is escaped in the pickup point selectors
* Retries no longer create duplicate shipments at PostNord: a label fetched for an order already
  in a shipped state is saved, and when two employees fetch a label for the same order at once,
  the second gets an error. A booking PostNord accepted with an unusable response can't be sent
  again: the order page shows it as "Received by PostNord, label missing", to be checked with
  PostNord
* An order without a pickup point (e.g. from a one-page checkout, or after changing the carrier)
  can be sent: the booking gets the pickup point nearest to the delivery address
* The order's tracking number is the first parcel's code of the latest shipment, and the
  "shipped" email links it. Before, codes were appended and dropped once they didn't fit
* The customer's order details list every shipment with links to PostNord's tracking page, and
  show the pickup point next to the addresses
* Fix pickup points for carriers with "Not to outdoor parcel locker" (M7): the checkout list,
  the booking edit page's search and the point assigned to an order that arrives without one
* The checkout says when no pickup points are found, and for an unknown postal code says "No
  pickup points found. Check the postal code." in the shop's language. PostNord's other
  explanations are shown as before; other errors, such as network errors, get a generic
  message. Placeholder points shown while searching can't be chosen
* If PostNord can't be reached when an order is placed, the pickup point's details are fetched
  when the booking is sent. Orders saved this way by earlier versions are handled the same way
* Fix the booking edit page and its pickup point search on PrestaShop 9
* Clearer errors when a step fails after PostNord has created the shipment, and for a missing
  return label PDF, an unknown booking or an unknown pickup point
* Fix the return label's filename and the send time shown on the order page
* "Debug mode" works: debug logs, which contain customer details, are only written when it's on
* Logs are rotated monthly (postnord-YYYY-MM.log, postnord-client-YYYY-MM.log), 3 months kept
* Finnish and Swedish translations of the storefront and back office are included. Texts that
  were always in English can be translated, and the country lists use the shop's country names
* The menu item is named in each language of the shop. Upgrading renames "Postnord Shipments"
  in the languages where it still has that name; a name changed in the back office is kept
* Some texts changed (PostNord, PrestaShop and API key are spelled correctly, and "Pickup point"
  is a storefront text), so translations made for them in International > Translations have to
  be made again

20261001 v1.1.6
========
* Quick-tested against PrestaShop 9.2.0 and its new ps_onepagecheckout module; pickup point
  selector works on the new checkout layout (not yet end-to-end tested with a live PostNord
  test account)
* Fix pickup point postcode prefill relying on a 'cart' hook parameter that PrestaShop core
  no longer passes to displayCarrierExtraContent
* Fix carrier-change detection in the pickup point selector not matching the Hummingbird theme's
  (and ps_onepagecheckout's) carrier markup
* Re-trigger the pickup point search after ps_onepagecheckout refreshes the carrier list via ajax

20260617 v1.1.5
========
* Add validator support for 8-character Party IDs 
* Validate Party ID against PostNord API when saving module settings

20251010 v1.1.4
========
* Add support for PrestaShop 9
* Drop support for PrestaShop 1.7
* Raise minimum PHP version to 8.1
* Add a new carrier setting: Enable pickup point selection
  * Pickup point selector no longer depends on the PostNord API reporting the "A7" (Optional service point)
    additional service as mandatory
* Fix pickup point selector compatibility with the Hummingbird theme
* Fix a bug where removing booking content lines depended on the number of parcels in the booking
* Refactor and optimize carrier settings JavaScript
  * Do most of the additional service filtering in PHP instead
* Fix "ALL" countries additional services not being selectable
* Update field names that have changed in the PostNord API

20230829 v1.1.3
========
* Fix undefined array key warning on module configuration page after module installation

20230627 v1.1.2
========
* Convert additional_service_codes inside carrier configurations from JSON string to array
* Take additional service codes into account when displaying pickup selector and doing order validation operations
* Remove old licenses from files
* Use the "displayHeader" hook instead of the deprecated "header" hook
* Move Party ID from address settings to basic settings
* Check Party ID validity when saving module settings form
* Filter out some service codes from being selectable:
  - InNight (48)
  - InNight Reverse (49)
  - Retail Delivery (59)
  - PostNord Part Loads (85)
  - Domestic Road (99)
* Fix a bug where an error would be displayed when saving carrier settings if the save handler couldn't find any
  valid service code / country combinations
* Filter out outdoor lockers if 'M7' additional service (Not to outdoor parcel locker) is selected
* Check that the order is a PostNord order before trying to fetch label using ajax

20230403 v1.1.1
========
* Update necessary JavaScript dependencies
* Remove unnecessary JavaScript dependencies

20230327 v1.1.0
========
* Bump version to 1.1.0
* Support Prestashop 8
