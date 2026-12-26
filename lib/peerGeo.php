<?php
/*
 * Peer geography for the network page: which countries the chain's peers are
 * in, over a window rather than at an instant.
 *
 * Inert unless settings "peer_geolocation" is true. Without it the collections
 * are never created (mongo_checkCollections), the loader never calls in here,
 * and every function below answers emptily, so a chain that has not asked for
 * the feature does no extra work and carries no extra data.
 *
 * Two pieces of state, both in MongoDB:
 *
 *   GEOIP  address ranges to country codes, loaded by script/loaderGeoIp.php
 *          from a public-domain source. Refreshed by the operator, monthly is
 *          plenty; addresses move between countries slowly.
 *   PEERS  one row per address the loader has seen, carrying last_seen and the
 *          country resolved when it was first placed. The country is cached on
 *          the row precisely so rendering the page costs no geo lookups: the
 *          page reads one aggregate and nothing else.
 *
 * What this is not: a map of where the chain's users are. It is a map of where
 * this node's peers are, which is biased by the node's own location, by peers
 * behind VPNs, and by the large share of nodes that sit in data centres rather
 * than where anybody lives. The page says so.
 */

  include_once __DIR__ . '/common.php';

    /* The one gate. Everything else here checks it. */
    function geo_enabled(){
        global $settings;
        return (isset($settings["peer_geolocation"]) && $settings["peer_geolocation"]);
    }

    /* How far back the page looks. A day matches the card's title and gives a
       sparse peer set time to fill a map; a live snapshot of eight peers does
       not. */
    function geo_windowSeconds() : int {
        global $settings;
        $h = (int)($settings["peer_window_hours"] ?? 24);
        if ($h < 1)    { $h = 1; }
        if ($h > 24*7) { $h = 24*7; }
        return $h * 3600;
    }

    /* How long a peer row survives after it was last seen. Must be at least the
       window, or the loader would delete rows the page still counts. */
    function geo_retentionSeconds() : int {
        global $settings;
        $d = (int)($settings["peer_retention_days"] ?? 7);
        if ($d < 1)  { $d = 1; }
        if ($d > 90) { $d = 90; }
        $s = $d * 86400;
        return max($s, geo_windowSeconds());
    }

    /* An address as the key the GEOIP table is sorted by.
     *
     * inet_pton gives the address as fixed-width big-endian bytes -- four for
     * IPv4, sixteen for IPv6 -- and bin2hex turns those into a fixed-width
     * lower-case hex string. Fixed width is what makes the strings sort in
     * address order, which is the whole basis of the range lookup. The loader
     * cuts its keys the same way from the same function, so the two sides
     * cannot drift apart.
     *
     * Returns an object with ->key and ->version, or null for anything that is
     * not an address.
     */
    function geo_ipSortKey($ip) : ?stdClass {
        if (!is_string($ip) && !is_numeric($ip)) { return null; }
        $ip = trim((string)$ip, "[]");
        if ($ip === "") { return null; }
        /* A daemon may report a Tor or I2P peer as a .onion or .b32.i2p name.
           Those have no address to place, and inet_pton would reject them
           anyway -- this is just the cheap test first. */
        if (strpos($ip, ':') === false && strpos($ip, '.') === false) { return null; }
        $packed = @inet_pton($ip);
        if ($packed === false) { return null; }
        $len = strlen($packed);
        if ($len === 16 &&
            substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            /* ::ffff:a.b.c.d -- an IPv4 address wearing an IPv6 coat. The geo
               table files it under IPv4, so unwrap it before cutting the key or
               the lookup searches the wrong family and finds nothing. */
            $packed = substr($packed, 12);
            $len = 4;
        }
        if ($len !== 4 && $len !== 16) { return null; }
        $res = new stdClass();
        $res->version = ($len === 4) ? 4 : 6;
        $res->key     = bin2hex($packed);
        return $res;
    }

    /* Records the peers the daemon is talking to right now.
     *
     * Called by the loader, not by a page: a page that wrote peer rows would
     * record the explorer's traffic rather than the chain's, and would make a
     * public request do an RPC round trip and a write.
     *
     * A peer whose country was already resolved under the live geo build is not
     * looked up again -- the run costs one query, one bulk write and a lookup
     * only for addresses it has not placed yet. A geo refresh changes the build
     * number, which re-resolves every peer once and then settles.
     */
    function geo_recordPeers($peers = null) : stdClass {
        $res = new stdClass();
        $res->seen = 0; $res->resolved = 0; $res->written = 0; $res->pruned = 0; $res->build = 0;
        if (!geo_enabled()) { return $res; }
        if (is_null($peers)) { $peers = getPeersInfo(); }
        if (!is_object($peers) || !isset($peers->outbound) || !isset($peers->inbound)) { return $res; }

        $now   = time();
        $build = db_getGeoIpBuild();
        $res->build = $build;

        /* Keyed by address: a daemon can hold two connections to one host, and
           peer_ip is unique, so the same address must not appear twice in one
           bulk write. */
        $by_ip = array();
        foreach (array_merge($peers->outbound, $peers->inbound) as $p){
            if (!empty($p->ip)) { $by_ip[(string)$p->ip] = $p; }
        }
        $res->seen = count($by_ip);
        if ($res->seen == 0) {
            $res->pruned = db_prunePeers($now - geo_retentionSeconds());
            return $res;
        }

        $placed = db_getPeerGeoBuilds(array_keys($by_ip));
        $rows   = array();
        foreach ($by_ip as $ip => $p){
            $row = array(
                'peer_ip'    => $ip,
                'last_seen'  => $now,
                'ip_version' => (int)($p->ipver ?? 4),
                'client'     => (string)($p->client ?? ''),
                'protocol'   => (int)($p->protocol ?? 0),
            );
            if ($build > 0 && (!isset($placed[$ip]) || $placed[$ip] !== $build)){
                $k = geo_ipSortKey($ip);
                /* An address the table does not cover, and an address with no
                   address at all (Tor), both store "". The page shows those as
                   Unknown; writing null instead would make the two cases differ
                   for no reason anyone can act on. */
                $row['country']   = is_null($k) ? '' : (string)db_lookupIpCountry($k->key, $k->version, $build);
                $row['geo_build'] = $build;
                $res->resolved++;
            }
            array_push($rows, $row);
        }
        $res->written = db_upsertPeers($rows);
        $res->pruned  = db_prunePeers($now - geo_retentionSeconds());
        return $res;
    }

    /* Countries for the addresses in a live getpeerinfo() snapshot, for the
     * peer tables, as address => country code ("" when it cannot be placed).
     *
     * The block loader has already resolved nearly every one of these, so this
     * is one read of PEERS rather than a geo lookup per row. A peer that
     * connected since the last loader run has no row yet; that address falls
     * through to a lookup of its own, which is why the live build is fetched
     * lazily -- a page where the cache answers everything, which is the usual
     * one, makes exactly one query.
     */
    function geo_peerCountries(array $ips) : array {
        $out = array();
        if (!geo_enabled()) { return $out; }
        $want = array();
        foreach ($ips as $ip){
            $ip = (string)$ip;
            if ($ip !== "") { $want[$ip] = true; }
        }
        if (count($want) == 0) { return $out; }

        $out   = db_getPeerCountries(array_keys($want));
        $build = null;
        foreach (array_keys($want) as $ip){
            if (array_key_exists($ip, $out)) { continue; }
            if (is_null($build)) { $build = db_getGeoIpBuild(); }
            if ($build <= 0) { break; }
            $k = geo_ipSortKey($ip);
            $out[$ip] = is_null($k) ? "" : (string)db_lookupIpCountry($k->key, $k->version, $build);
        }
        return $out;
    }

    /* The country tag that follows an address in the peer tables.
     *
     * Deliberately not a column of its own. The country is a property of the
     * address rather than of the node answering on it -- a peer behind a VPN,
     * or in a rented rack, is tagged with where the address is registered and
     * not with where anybody is -- and sitting it against the address says so.
     * A heading of its own would quietly promote a guess to a field.
     *
     * Empty for an address with no answer, so a row says nothing rather than
     * saying "Unknown" thirty times down a table.
     */
    function geo_countryTag($cc) : string {
        $cc = strtoupper(trim((string)$cc));
        if (!preg_match('/^[A-Z]{2}$/', $cc)) { return ""; }
        return " <span class=\"peer-cc\" title=\"".h(geo_countryName($cc))."\">&middot; ".$cc."</span>";
    }

    /* What the page draws: peers per country over the window.
     *
     * ->counts   country code => peers, descending, known countries only
     * ->unknown  peers the geo table could not place
     * ->total    every peer in the window, placed or not
     * ->max      the largest single country, for scaling the map
     */
    function geo_getGeography(?int $window_sec = null) : stdClass {
        $res = new stdClass();
        $res->counts  = array();
        $res->unknown = 0;
        $res->total   = 0;
        $res->max     = 0;
        $res->window  = is_null($window_sec) ? geo_windowSeconds() : (int)$window_sec;
        if (!geo_enabled()) { return $res; }
        foreach (db_getPeerCountryCounts(time() - $res->window) as $cc => $n){
            $n = (int)$n;
            $res->total += $n;
            if ((string)$cc === ''){ $res->unknown = $n; continue; }
            $res->counts[(string)$cc] = $n;
            if ($n > $res->max) { $res->max = $n; }
        }
        return $res;
    }

    /* Which of five shades a country gets on the map.
     *
     * Five steps, not a continuous ramp: on a peer set of a few dozen most
     * countries hold one peer, and a continuous ramp would render almost the
     * whole map in the faintest shade with one country bright. Banding keeps
     * the single-peer countries legible while still showing where the mass is.
     */
    function geo_mapShade(int $n, int $max) : int {
        if ($n <= 0 || $max <= 0) { return 0; }
        $step = (int)ceil(($n / $max) * 5);
        if ($step < 1) { $step = 1; }
        if ($step > 5) { $step = 5; }
        return $step;
    }

    /* The map, inlined and coloured.
     *
     * public/img/world-map.svg carries one element per country, each keyed
     * "pm-" plus its ISO alpha-2 code: a shape for a country big enough to see
     * at this width, a marker for one that is not. Singapore and Hong Kong hold
     * a real share of most chains' nodes and are each a fraction of a pixel
     * across, so without the markers the map would silently drop the countries
     * it most needs to show.
     *
     * Colour goes on as a fill attribute rather than a stylesheet rule or a
     * style block: an attribute is not affected by the Content-Security-Policy
     * at all, and it keeps the whole feature inside this file and the SVG
     * rather than leaking a per-country rule into a skin an operator has
     * copied. Every shade is one hue from the chain's own chart palette at a
     * different alpha, so the map agrees with the doughnut beside it and
     * composites correctly over a light skin and a dark one alike.
     *
     * Inlined rather than linked because the fills are per-request data; a
     * cacheable <img> cannot carry them.
     */
    function geo_renderMap(stdClass $geo) : string {
        global $settings;
        $file = __DIR__ . '/../public/img/world-map.svg';
        $svg = @file_get_contents($file);
        if ($svg === false || $svg === '') { return ''; }

        $hue = "#4a90d9";
        if (isset($settings["chart_colors"]) && is_array($settings["chart_colors"]) &&
            count($settings["chart_colors"]) > 0){
            $hue = (string)$settings["chart_colors"][0];
        }
        /* A country with no peers still has to read as a country, so the base is
           the same hue at an alpha that tints the card rather than covering it. */
        $base   = hex2rgba($hue, 0.14);
        $stroke = hex2rgba($hue, 0.30);
        $shades = array(
            1 => hex2rgba($hue, 0.34),
            2 => hex2rgba($hue, 0.50),
            3 => hex2rgba($hue, 0.66),
            4 => hex2rgba($hue, 0.82),
            5 => hex2rgba($hue, 1.00),
        );

        /* fill and stroke are inherited in SVG, so the root carries what every
           country shares and only a country with peers is touched below. */
        $svg = preg_replace('/^<svg /',
                            '<svg class="peer-map" fill="'.$base.'" stroke="'.$stroke.
                            '" stroke-width="0.4" stroke-linejoin="round" ',
                            $svg, 1);

        $counts = $geo->counts;
        $max    = (int)$geo->max;
        $svg = preg_replace_callback(
            '/<(path|circle)\s+id="pm-([A-Z]{2})"([^>]*?)\/>/',
            function($m) use ($counts, $max, $shades) {
                $cc = $m[2];
                if (!isset($counts[$cc])) { return $m[0]; }
                $n     = (int)$counts[$cc];
                $shade = geo_mapShade($n, $max);
                $fill  = isset($shades[$shade]) ? $shades[$shade] : $shades[1];
                $label = geo_countryName($cc).': '.number_format($n).' peer'.($n == 1 ? '' : 's');
                return '<'.$m[1].' id="pm-'.$cc.'"'.$m[3].' fill="'.$fill.'">'.
                       '<title>'.h($label).'</title></'.$m[1].'>';
            },
            $svg);
        return $svg;
    }

    /* ISO 3166-1 alpha-2 to an English name.
     *
     * Generated from the same Natural Earth country set as
     * public/img/world-map.svg, so every code named here has a shape or a
     * marker on that map and nothing can be counted that cannot be drawn. An
     * unrecognised code is returned as itself rather than hidden, so a geo
     * database that learns a new code shows it instead of losing the peers.
     */
    function geo_countryName($cc) : string {
        static $names = array(
            "AD" => "Andorra",
            "AE" => "United Arab Emirates",
            "AF" => "Afghanistan",
            "AG" => "Antigua and Barbuda",
            "AI" => "Anguilla",
            "AL" => "Albania",
            "AM" => "Armenia",
            "AO" => "Angola",
            "AR" => "Argentina",
            "AS" => "American Samoa",
            "AT" => "Austria",
            "AU" => "Australia",
            "AW" => "Aruba",
            "AX" => "Åland Islands",
            "AZ" => "Azerbaijan",
            "BA" => "Bosnia and Herzegovina",
            "BB" => "Barbados",
            "BD" => "Bangladesh",
            "BE" => "Belgium",
            "BF" => "Burkina Faso",
            "BG" => "Bulgaria",
            "BH" => "Bahrain",
            "BI" => "Burundi",
            "BJ" => "Benin",
            "BL" => "Saint Barthélemy",
            "BM" => "Bermuda",
            "BN" => "Brunei Darussalam",
            "BO" => "Bolivia",
            "BR" => "Brazil",
            "BS" => "Bahamas",
            "BT" => "Bhutan",
            "BW" => "Botswana",
            "BY" => "Belarus",
            "BZ" => "Belize",
            "CA" => "Canada",
            "CD" => "Democratic Republic of the Congo",
            "CF" => "Central African Republic",
            "CG" => "Republic of the Congo",
            "CH" => "Switzerland",
            "CI" => "Côte d'Ivoire",
            "CK" => "Cook Islands",
            "CL" => "Chile",
            "CM" => "Cameroon",
            "CN" => "People's Republic of China",
            "CO" => "Colombia",
            "CR" => "Costa Rica",
            "CU" => "Cuba",
            "CV" => "Cape Verde",
            "CW" => "Curaçao",
            "CY" => "Cyprus",
            "CZ" => "Czech Republic",
            "DE" => "Germany",
            "DJ" => "Djibouti",
            "DK" => "Denmark",
            "DM" => "Dominica",
            "DO" => "Dominican Republic",
            "DZ" => "Algeria",
            "EC" => "Ecuador",
            "EE" => "Estonia",
            "EG" => "Egypt",
            "EH" => "Western Sahara",
            "ER" => "Eritrea",
            "ES" => "Spain",
            "ET" => "Ethiopia",
            "FI" => "Finland",
            "FJ" => "Fiji",
            "FK" => "Falkland Islands (Malvinas)",
            "FM" => "Micronesia, Federated States of",
            "FO" => "Faroe Islands",
            "FR" => "France",
            "GA" => "Gabon",
            "GB" => "United Kingdom",
            "GD" => "Grenada",
            "GE" => "Georgia",
            "GG" => "Guernsey",
            "GH" => "Ghana",
            "GL" => "Greenland",
            "GM" => "Republic of The Gambia",
            "GN" => "Guinea",
            "GQ" => "Equatorial Guinea",
            "GR" => "Greece",
            "GS" => "South Georgia and the South Sandwich Islands",
            "GT" => "Guatemala",
            "GU" => "Guam",
            "GW" => "Guinea-Bissau",
            "GY" => "Guyana",
            "HK" => "Hong Kong",
            "HM" => "Heard Island and McDonald Islands",
            "HN" => "Honduras",
            "HR" => "Croatia",
            "HT" => "Haiti",
            "HU" => "Hungary",
            "ID" => "Indonesia",
            "IE" => "Ireland",
            "IL" => "Israel",
            "IM" => "Isle of Man",
            "IN" => "India",
            "IO" => "British Indian Ocean Territory",
            "IQ" => "Iraq",
            "IR" => "Islamic Republic of Iran",
            "IS" => "Iceland",
            "IT" => "Italy",
            "JE" => "Jersey",
            "JM" => "Jamaica",
            "JO" => "Jordan",
            "JP" => "Japan",
            "KE" => "Kenya",
            "KG" => "Kyrgyzstan",
            "KH" => "Cambodia",
            "KI" => "Kiribati",
            "KM" => "Comoros",
            "KN" => "Saint Kitts and Nevis",
            "KP" => "North Korea",
            "KR" => "South Korea",
            "KW" => "Kuwait",
            "KY" => "Cayman Islands",
            "KZ" => "Kazakhstan",
            "LA" => "Lao People's Democratic Republic",
            "LB" => "Lebanon",
            "LC" => "Saint Lucia",
            "LI" => "Liechtenstein",
            "LK" => "Sri Lanka",
            "LR" => "Liberia",
            "LS" => "Lesotho",
            "LT" => "Lithuania",
            "LU" => "Luxembourg",
            "LV" => "Latvia",
            "LY" => "Libya",
            "MA" => "Morocco",
            "MC" => "Monaco",
            "MD" => "Moldova, Republic of",
            "ME" => "Montenegro",
            "MF" => "Saint Martin (French part)",
            "MG" => "Madagascar",
            "MH" => "Marshall Islands",
            "MK" => "The Republic of North Macedonia",
            "ML" => "Mali",
            "MM" => "Myanmar",
            "MN" => "Mongolia",
            "MO" => "Macao",
            "MP" => "Northern Mariana Islands",
            "MR" => "Mauritania",
            "MS" => "Montserrat",
            "MT" => "Malta",
            "MU" => "Mauritius",
            "MV" => "Maldives",
            "MW" => "Malawi",
            "MX" => "Mexico",
            "MY" => "Malaysia",
            "MZ" => "Mozambique",
            "NA" => "Namibia",
            "NC" => "New Caledonia",
            "NE" => "Niger",
            "NF" => "Norfolk Island",
            "NG" => "Nigeria",
            "NI" => "Nicaragua",
            "NL" => "Netherlands",
            "NO" => "Norway",
            "NP" => "Nepal",
            "NR" => "Nauru",
            "NU" => "Niue",
            "NZ" => "New Zealand",
            "OM" => "Oman",
            "PA" => "Panama",
            "PE" => "Peru",
            "PF" => "French Polynesia",
            "PG" => "Papua New Guinea",
            "PH" => "Philippines",
            "PK" => "Pakistan",
            "PL" => "Poland",
            "PM" => "Saint Pierre and Miquelon",
            "PN" => "Pitcairn",
            "PR" => "Puerto Rico",
            "PS" => "State of Palestine",
            "PT" => "Portugal",
            "PW" => "Palau",
            "PY" => "Paraguay",
            "QA" => "Qatar",
            "RO" => "Romania",
            "RS" => "Serbia",
            "RU" => "Russian Federation",
            "RW" => "Rwanda",
            "SA" => "Saudi Arabia",
            "SB" => "Solomon Islands",
            "SC" => "Seychelles",
            "SD" => "Sudan",
            "SE" => "Sweden",
            "SG" => "Singapore",
            "SH" => "Saint Helena",
            "SI" => "Slovenia",
            "SK" => "Slovakia",
            "SL" => "Sierra Leone",
            "SM" => "San Marino",
            "SN" => "Senegal",
            "SO" => "Somalia",
            "SR" => "Suriname",
            "SS" => "South Sudan",
            "ST" => "São Tomé and Príncipe",
            "SV" => "El Salvador",
            "SX" => "Sint Maarten (Dutch part)",
            "SY" => "Syrian Arab Republic",
            "SZ" => "Eswatini",
            "TC" => "Turks and Caicos Islands",
            "TD" => "Chad",
            "TF" => "French Southern Territories",
            "TG" => "Togo",
            "TH" => "Thailand",
            "TJ" => "Tajikistan",
            "TL" => "Timor-Leste",
            "TM" => "Turkmenistan",
            "TN" => "Tunisia",
            "TO" => "Tonga",
            "TR" => "Türkiye",
            "TT" => "Trinidad and Tobago",
            "TW" => "Taiwan",
            "TZ" => "United Republic of Tanzania",
            "UA" => "Ukraine",
            "UG" => "Uganda",
            "US" => "United States of America",
            "UY" => "Uruguay",
            "UZ" => "Uzbekistan",
            "VA" => "Holy See (Vatican City State)",
            "VC" => "Saint Vincent and the Grenadines",
            "VE" => "Venezuela",
            "VG" => "Virgin Islands, British",
            "VI" => "Virgin Islands, U.S.",
            "VN" => "Vietnam",
            "VU" => "Vanuatu",
            "WF" => "Wallis and Futuna",
            "WS" => "Samoa",
            "YE" => "Yemen",
            "ZA" => "South Africa",
            "ZM" => "Zambia",
            "ZW" => "Zimbabwe",
        );
        $cc = strtoupper(trim((string)$cc));
        if ($cc === "") { return "Unknown"; }
        return isset($names[$cc]) ? $names[$cc] : $cc;
    }
?>
