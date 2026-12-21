NEXT VERSION
========
* Security: don't show the PostNord API key to shoppers when a pickup point search fails
  with a network error (timeout, DNS, connection error); the storefront now shows a generic
  message and the details are logged
* The pickup point search shows PostNord's own explanations (e.g. "Postalcode not found") as
  before, but other errors, such as PostNord's error pages, only as a generic message
* Security: send the API key to PostNord in an apikey header instead of the URL, so it is no
  longer in error messages or log files
* The "Debug mode" setting now works: debug logs, which contain customer details, are only
  written when it is on
* Log files are rotated monthly (postnord-YYYY-MM.log, postnord-client-YYYY-MM.log) and the
  last 3 months are kept. The old postnord.log and postnord-client.log are no longer written to
  and can contain API keys and customer details: delete them
* Escape PostNord data and error messages in the pickup point selectors
* Security: the order confirmation page no longer shows the pickup point of another
  customer's order when id_order is changed in the confirmation link
* Security: check the employee's "PostNord Shipments" permissions on all admin actions:
  view (read) for the shipment list and showing labels that have already been fetched,
  add (create) for creating bookings and fetching labels from PostNord, edit (update) for
  editing bookings. Previously only the shipment list was checked. A denied request shows
  an "Access denied." message on the order's page or, when the order isn't known, on the
  orders page
* Upgrading gives view, add and edit on the "PostNord Shipments" tab to the profiles that
  could already use the module: those with view permission on the module (they see its
  buttons on the order page) or on the tab. Check them in Advanced Parameters > Team >
  Permissions after upgrading. Other profiles get no permissions
* Fix the service point search on the booking edit page being denied to all employees on
  PrestaShop 9
* Fix a fetched label not always being saved to the booking when "Fetch both labels" is off:
  if the order was already in a shipped state, the booking stayed unsent and fetching its
  label again created another shipment at PostNord
* If adding the tracking number, changing the order status or fetching the return label fails
  after PostNord has created the shipment, the error says that the shipment and its label were
  saved, so the remaining step can be done by hand
* Fix the return label's filename (it was just "return")
* Opening the edit page of a booking that doesn't exist shows an error on the bookings list
  instead of a server error
* The order's tracking number is now the first parcel's code of the most recently sent
  booking. Before, codes were appended to it, and once they no longer fit in its 64 characters
  (a fourth parcel or shipment) the new codes were dropped, so a shipment with 4 or more
  parcels got no tracking number at all. All codes are still listed on the admin order page
  and on the customer's order details
* The tracking link in the "shipped" email now links the order's tracking number. Before, it
  came from the order's oldest booking, and was missing if that booking had no label
* If PostNord accepts a booking but its response can't be used (no labels, or a parcel
  marked as failed), the booking keeps PostNord's booking id and can't be sent again, so a
  retry no longer creates another shipment. The error says to check the shipment with PostNord.
  The order page shows such a booking as "Received by PostNord, label missing", without the
  edit and fetch links
* Two employees fetching a label for the same order at the same moment no longer create two
  shipments: the second gets an error
* A return label response without a PDF gives an error instead of saving an empty label
* The booking's send time on the order page showed the month in place of the seconds
* Fix the pickup point list not loading at checkout for carriers with "Not to outdoor parcel
  locker" (M7) when PostNord's results included an outdoor locker
* The pickup point assigned automatically when an order arrives without one (e.g. from a
  one-page checkout) is no longer left empty for M7 carriers when the nearest point is an
  outdoor locker
* The checkout says when no pickup points were found instead of showing an empty list
* Fix the booking edit page failing to open on PrestaShop 9 when it shows the pickup point
  picker
* The booking edit page's pickup point search now also leaves out outdoor lockers for carriers
  with M7. When nothing is found it says so, instead of showing "Bad Request", and the current
  pickup point stays chosen
* The placeholder pickup points shown while searching can no longer be chosen
* If PostNord can't be reached when an order is placed, the pickup point's details are no
  longer saved as the error. They are fetched again when the booking is sent, and orders saved
  with the error by earlier versions are handled the same way. The details are also fetched
  again if those saved are for a different pickup point than the booking's
* An unknown pickup point id gives an error on the booking form instead of a server error
* The customer's order details (order history and guest tracking) list every sent shipment
  with each parcel's tracking code, linked to PostNord's tracking page. This includes
  shipments sent to home delivery, and orders whose carrier was changed after sending
* The pickup point in the customer's order details is a box next to the addresses in both
  the classic and the hummingbird theme. Before, it could float onto the next box
* Finnish and Swedish translations of the module's storefront texts are included. Translations
  made in International > Translations still take precedence
* When PostNord doesn't find the postal code, the checkout says "No pickup points found. Check
  the postal code." in the shop's language instead of PostNord's English "Postalcode not
  found". PostNord's other explanations are still shown as is
* The checkout no longer shows untranslatable English: the placeholder pickup points shown
  while searching say "Searching…" instead of a sample address, and when saving the chosen
  pickup point fails, a translatable message is shown above the pickup points instead of an
  English browser alert
* "Pickup point" on the order pages and in the order confirmation email is now one of the
  storefront texts (Modules.Vgpostnord.Shop) instead of the back office texts, so a translation
  made for it under the back office texts has to be made again. The email uses the customer's
  language also when an employee's action sends it
* An order that arrived without a pickup point (e.g. from a one-page checkout), and that
  couldn't be given one because PostNord couldn't be reached, can now be sent: the booking
  gets the pickup point nearest to the delivery address when it is sent, and once PostNord
  has created the shipment the order pages show it. Before, sending failed with "Service
  point ID or data missing from booking" and for most services the back office had no way to
  choose one. The same applies when changing the order's carrier cleared the booking's pickup
  point. The log now has PostNord's reason when no point can be given when the order arrives
* Finnish and Swedish translations of the module's back office texts are included. Translations
  made in International > Translations still take precedence
* Back office texts that were always in English can now be translated: "Show" for a return
  label on the order page, "Open labels" in the bulk label window, "Quantity", "Currency" and
  "Category of item" in the customs declaration, the shipment list's "Action" column, and
  "If left empty" in the pickup point type notes. The sender and return address country lists
  use the shop's own country names
* The "PostNord Shipments" menu item is named in each language of the shop, also in languages
  added later. Upgrading renames it in the languages where it still has the name "Postnord
  Shipments" it got at install; a name changed in the back office is kept
* The back office texts spell PostNord, PrestaShop and API key correctly. A translation made in
  International > Translations for a text with the old spelling no longer applies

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
