<?php
    /**
     * IP-to-country range loader for the network page's peer map.
     *
     * Fills GEOIP from a public-domain address-to-country database so the
     * explorer can place a peer without asking anybody. Nothing is sent
     * anywhere at page time, and no peer address ever leaves the host: the only
     * outbound request this feature makes is the one below, for the database
     * itself, made by the operator on a schedule rather than by a visitor.
     *
     * The default source is @ip-location-db/geo-whois-asn-country, built from
     * registry whois and published geofeeds and released under CC0-1.0, so it
     * carries no attribution condition on a public page. Two CSV files, IPv4
     * and IPv6, each row "start,end,CC" with no header. Override either with
     * the "geoip_sources" setting to use another database in that shape.
     *
     * A run writes a whole new build beside the live one and only moves the
     * marker when the last row is in. A run that dies halfway therefore changes
     * nothing: the previous build is still the live one, the page keeps
     * answering, and the next run starts clean. The old build is deleted after
     * the switch, not before.
     *
     * Addresses move between countries slowly. Monthly is plenty:
     *
     *   0 4 1 * *  cd /path/to/explorer && php script/loaderGeoIp.php --yes
     *
     *   php script/loaderGeoIp.php                 # report the live build, write nothing
     *   php script/loaderGeoIp.php --yes           # download and load a new build
     *   php script/loaderGeoIp.php --yes --keep    # load, but leave the old build in place
     *   php script/loaderGeoIp.php --test 8.8.8.8  # look one address up in the live build
     */
    require __DIR__ . '/../settings.php';
    global $settings;
    include_once __DIR__ . '/../lib/explorerDb.php';
    include_once __DIR__ . '/../lib/explorerUi.php';

    date_default_timezone_set($settings["timezone"]);

    $do_write = in_array("--yes", $argv);
    $do_keep  = in_array("--keep", $argv);
    $test_ix  = array_search("--test", $argv);
    $test_ip  = ($test_ix !== false && isset($argv[$test_ix+1])) ? $argv[$test_ix+1] : null;

    // Rows per bulk write. Large enough that half a million rows is a hundred
    // round trips, small enough that one batch is a few megabytes of BSON.
    $BATCH = 5000;

    $DEFAULT_SOURCES = array(
        4 => "https://cdn.jsdelivr.net/npm/@ip-location-db/geo-whois-asn-country/geo-whois-asn-country-ipv4.csv",
        6 => "https://cdn.jsdelivr.net/npm/@ip-location-db/geo-whois-asn-country/geo-whois-asn-country-ipv6.csv",
    );

    print(PHP_EOL."Peer geolocation database".PHP_EOL);
    print(str_repeat("-", 64).PHP_EOL);

    if (!geo_enabled()){
        print("peer_geolocation is off, so this chain has no GEOIP to fill.".PHP_EOL);
        print("Set \"peer_geolocation\" => true in settings.php, then run this again.".PHP_EOL);
        exit(1);
    }

    /* The feature's two collections, made here rather than by script/create.php,
       which provisions a whole host and wants root to do it. Turning the map on
       is one script, and a second run says nothing because nothing is missing. */
    try {
        $made = db_ensurePeerCollections();
        if (count($made) > 0){
            print("Collections : created ".implode(", ", $made).PHP_EOL);
        }
    } catch (Exception $e) {
        print("Cannot create the PEERS and GEOIP collections: ".$e->getMessage().PHP_EOL);
        print("Check that db_user in settings.php has readWrite on db_name.".PHP_EOL);
        exit(1);
    }

    $live = db_getGeoIpBuild();
    if ($live > 0){
        print("Live build  : ".$live." (".date("Y-m-d H:i", $live).")".PHP_EOL);
    } else {
        print("Live build  : none, the peer map cannot place anybody yet".PHP_EOL);
    }

    /* --test: the one command that answers "is this actually working". Uses the
       same two functions the loader and the page use, so a correct answer here
       means the whole path is sound. */
    if (!is_null($test_ip)){
        $k = geo_ipSortKey($test_ip);
        if (is_null($k)){
            print(PHP_EOL.$test_ip." is not an IP address.".PHP_EOL);
            exit(1);
        }
        $cc = db_lookupIpCountry($k->key, $k->version, $live);
        print(PHP_EOL.$test_ip." -> key ".$k->key." (IPv".$k->version.")".PHP_EOL);
        print("           -> ".(is_null($cc) ? "not in the database" : $cc." (".geo_countryName($cc).")").PHP_EOL);
        exit(is_null($cc) ? 1 : 0);
    }

    $sources = $DEFAULT_SOURCES;
    if (isset($settings["geoip_sources"]) && is_array($settings["geoip_sources"])){
        foreach ([4, 6] as $v){
            if (isset($settings["geoip_sources"][$v])){ $sources[$v] = (string)$settings["geoip_sources"][$v]; }
        }
    }
    print("Source IPv4 : ".$sources[4].PHP_EOL);
    print("Source IPv6 : ".$sources[6].PHP_EOL);

    if (!$do_write){
        print(PHP_EOL."Report only. Run again with --yes to download and load a new build.".PHP_EOL);
        exit(0);
    }

    $tmp_dir = __DIR__ . '/tmp';
    if (!is_dir($tmp_dir) && !@mkdir($tmp_dir, 0775, true)){
        print(PHP_EOL."Cannot create ".$tmp_dir.PHP_EOL);
        exit(1);
    }

    /* The build number is the moment the run started. It only ever has to be
       greater than the live one and readable in a report, and a timestamp is
       both without needing a sequence stored anywhere. */
    $build = time();
    if ($build <= $live){ $build = $live + 1; }
    print(PHP_EOL."New build   : ".$build.PHP_EOL);

    $total = 0;
    $skipped_total = 0;
    foreach ([4, 6] as $ver){
        $url  = $sources[$ver];
        $file = $tmp_dir . '/geoip-v' . $ver . '.csv';
        print(PHP_EOL."IPv".$ver.PHP_EOL);
        print("  downloading ...".PHP_EOL);

        $ch = curl_init($url);
        $fh = @fopen($file, 'wb');
        if ($fh === false){ print("  cannot write ".$file.PHP_EOL); exit(1); }
        curl_setopt_array($ch, array(
            CURLOPT_FILE           => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_USERAGENT      => 'solus-explorer geoip loader',
        ));
        $ok   = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fh);
        if ($ok === false){
            print("  download failed: ".($err !== "" ? $err : "HTTP ".$code).PHP_EOL);
            print("  Nothing was written. Build ".($live > 0 ? $live : "(none)")." is still live.".PHP_EOL);
            exit(1);
        }
        print("  ".number_format((int)filesize($file))." bytes".PHP_EOL);

        $fh = @fopen($file, 'r');
        if ($fh === false){ print("  cannot read ".$file.PHP_EOL); exit(1); }
        $rows = array();
        $n = 0; $skipped = 0; $line_no = 0;
        while (($line = fgets($fh)) !== false){
            $line_no++;
            $line = trim($line);
            if ($line === "" || $line[0] === '#') { continue; }
            $parts = explode(',', $line);
            if (count($parts) < 3){ $skipped++; continue; }
            $s = geo_ipSortKey(trim($parts[0]));
            $e = geo_ipSortKey(trim($parts[1]));
            $c = strtoupper(trim($parts[2]));
            /* Both ends must parse, both must be the family of the file, and the
               range must not run backwards. A row that fails any of those would
               sit in the table answering wrongly rather than not at all, which
               is the one failure mode a lookup cannot detect. */
            if (is_null($s) || is_null($e) || $s->version !== $ver || $e->version !== $ver ||
                strlen($c) !== 2 || strcmp($s->key, $e->key) > 0){
                $skipped++;
                continue;
            }
            array_push($rows, array('s' => $s->key, 'e' => $e->key, 'c' => $c, 'v' => $ver));
            if (count($rows) >= $BATCH){
                $n += db_insertGeoIpRanges($build, $rows);
                $rows = array();
                if ($n % 100000 < $BATCH){ print("  ".number_format($n)." ranges".PHP_EOL); }
            }
        }
        fclose($fh);
        if (count($rows) > 0){ $n += db_insertGeoIpRanges($build, $rows); }
        @unlink($file);

        print("  ".number_format($n)." ranges loaded".($skipped > 0 ? ", ".number_format($skipped)." rows skipped" : "").PHP_EOL);
        if ($n == 0){
            print("  No usable rows. Nothing is switched over; build ".($live > 0 ? $live : "(none)")." is still live.".PHP_EOL);
            db_deleteGeoIpBuildsExcept($live);
            exit(1);
        }
        $total += $n;
        $skipped_total += $skipped;
    }

    /* The switch. Everything above wrote rows nothing was reading; this one line
       is where the new build becomes the answer. */
    if (!db_setGeoIpBuild($build, $total)){
        print(PHP_EOL."Could not move the build marker. Build ".($live > 0 ? $live : "(none)")." is still live.".PHP_EOL);
        exit(1);
    }
    print(PHP_EOL."Build ".$build." is live: ".number_format($total)." ranges".
          ($skipped_total > 0 ? ", ".number_format($skipped_total)." rows skipped" : "").PHP_EOL);

    if ($do_keep){
        print("Old build kept (--keep). Remove it with a later run without --keep.".PHP_EOL);
    } else {
        $gone = db_deleteGeoIpBuildsExcept($build);
        print(number_format($gone)." ranges from earlier builds removed.".PHP_EOL);
    }

    /* A loaded table that cannot answer is worth catching here rather than on
       the page. These three are in every copy of the database. */
    print(PHP_EOL."Check".PHP_EOL);
    foreach (["8.8.8.8", "1.1.1.1", "2001:4860:4860::8888"] as $ip){
        $k  = geo_ipSortKey($ip);
        $cc = is_null($k) ? null : db_lookupIpCountry($k->key, $k->version, $build);
        print("  ".str_pad($ip, 24)." ".(is_null($cc) ? "not found" : $cc." (".geo_countryName($cc).")").PHP_EOL);
    }
    print(PHP_EOL."The peer map fills as the block loader records peers; give it one window.".PHP_EOL);
    exit(0);
?>
