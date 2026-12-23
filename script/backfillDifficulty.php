<?php
    /**
     * Difficulty and hashrate backfill for the stats page.
     *
     * CHAINSTATS takes avgDifficulty and avgHashrate from CHAINMETRICS, which the
     * metrics loader samples from the daemon every few minutes. That series starts
     * the day the explorer was stood up, so every day before it has no point and the
     * Proof-of-Work charts draw an empty grid with correctly scaled axes. On a chain
     * added years after its genesis that is almost the whole history.
     *
     * Difficulty is recorded in every block, so it can be rebuilt exactly. Hashrate
     * is not stored anywhere, but it does not need to be guessed from a target block
     * time: getnetworkhashps is work divided by time, and work per block is
     * difficulty * 2^32, so summing difficulty over a day and dividing by the day's
     * length reconstructs the same quantity the daemon reports.
     *
     * Only days that are MISSING the field are filled. Days the metrics loader has
     * already measured are left alone unless --overwrite is given, because a sampled
     * reading is the real one and this is a reconstruction.
     *
     * The current day is never written: it is still accumulating, so its work total
     * divided by a full 86400 would read low until midnight.
     *
     *   php script/backfillDifficulty.php                     # report only, writes nothing
     *   php script/backfillDifficulty.php --yes               # fill missing avgDifficulty
     *   php script/backfillDifficulty.php --yes --hashrate    # also fill avgHashrate
     *   php script/backfillDifficulty.php --yes --overwrite   # replace measured values too
     */
    require __DIR__ . '/../settings.php';
    global $settings;
    include_once __DIR__ . '/../lib/explorerDb.php';
    include_once __DIR__ . '/../lib/explorerUi.php';

    use Decimal\Decimal;

    date_default_timezone_set($settings["timezone"]);

    $do_write     = in_array("--yes", $argv);
    $do_hashrate  = in_array("--hashrate", $argv);
    $do_overwrite = in_array("--overwrite", $argv);
    $granularity  = 86400;

    // work done by one block at difficulty 1, and the basis of every hashrate estimate
    $WORK_PER_DIFFICULTY = "4294967296";       // 2^32

    /* Hashrate for the report only. The stats page formats its own on the client, so
     * this exists to make the sample lines readable and is never stored. */
    function bf_formatHashrate($hr){
        $units = ["H/s","kH/s","MH/s","GH/s","TH/s","PH/s","EH/s"];
        $v = (float)(string)$hr; $i = 0;
        while ($v >= 1000 && $i < count($units)-1){ $v = $v/1000; $i++; }
        return sprintf("%.2f %s", $v, $units[$i]);
    }

    print(PHP_EOL."Difficulty backfill".PHP_EOL);
    print(str_repeat("-", 64).PHP_EOL);

    if (!isset($settings["calculate_chain_stats"]) || !$settings["calculate_chain_stats"]){
        print("calculate_chain_stats is off, so this chain has no CHAINSTATS to fill.".PHP_EOL);
        exit(1);
    }

    $genesis = db_getBlockByHeight(0);
    if (count($genesis) < 1){ print("Genesis block not found, aborting.".PHP_EOL); exit(1); }

    $now        = time();
    $from_time  = $genesis[0]->block_time_sec - ($genesis[0]->block_time_sec % $granularity);
    $to_time    = $now - ($now % $granularity);        // start of today: today is excluded

    printf("  range          %s .. %s (complete days only)".PHP_EOL,
        date("Y-m-d", $from_time), date("Y-m-d", $to_time - $granularity));
    printf("  mode           %s%s%s".PHP_EOL,
        $do_write ? "WRITE" : "dry run",
        $do_hashrate ? ", hashrate" : ", difficulty only",
        $do_overwrite ? ", OVERWRITING measured values" : "");

    print("  reading blocks...");
    $days = db_getBlockDifficultyAggregatesByGranularity($from_time, $to_time, $granularity);
    printf(" %s days with blocks".PHP_EOL, number_format(count($days)));
    if (count($days) < 1){ print("Nothing to do.".PHP_EOL); exit(0); }

    print("  reading chainstats...");
    $present = array();
    foreach (db_getChainStatsMetricPresence($from_time, $to_time) as $row){
        $present[(string)$row->_id] = [
            "difficulty" => (isset($row->avgDifficulty) && !is_null($row->avgDifficulty)),
            "hashrate"   => (isset($row->avgHashrate)   && !is_null($row->avgHashrate)),
        ];
    }
    printf(" %s rows".PHP_EOL.PHP_EOL, number_format(count($present)));

    $n_written = 0; $n_skipped_present = 0; $n_no_row = 0; $n_examined = 0;
    $first_written = null; $last_written = null;
    $samples = array();

    foreach ($days as $d){
        $n_examined++;
        $key = (string)$d->_id;

        if (!array_key_exists($key, $present)){
            // blocks exist for this day but CHAINSTATS has no row. Upserting one here
            // would create a document holding nothing but a difficulty, so leave it and
            // report it: the metrics loader's own rebuild is what should create the row.
            $n_no_row++;
            continue;
        }

        $need_d = $do_overwrite || !$present[$key]["difficulty"];
        $need_h = $do_hashrate && ($do_overwrite || !$present[$key]["hashrate"]);
        if (!$need_d && !$need_h){ $n_skipped_present++; continue; }

        $upd = new stdClass();
        $upd->_id = $d->_id;

        $avg = @cdec($d->avgDifficulty);
        if ($need_d){ $upd->avgDifficulty = @cmdec($avg); }

        $hr = null;
        if ($need_h){
            // work / time, exactly as getnetworkhashps defines it
            $hr = (@cdec($d->sumDifficulty) * @cdec($WORK_PER_DIFFICULTY)) / @cdec((string)$granularity);
            $upd->avgHashrate = @cmdec($hr);
        }

        if (count($samples) < 3 || $n_examined == count($days)){
            $samples[] = sprintf("    %s  blocks %6s  difficulty %18s%s",
                date("Y-m-d", $d->_id), number_format($d->blocks), $avg->toFixed(3),
                is_null($hr) ? "" : sprintf("  hashrate %s", bf_formatHashrate($hr)));
        }

        if ($do_write){
            if (!db_updateChainStats($upd)){
                printf(PHP_EOL."  write failed on %s, aborting.".PHP_EOL, date("Y-m-d", $d->_id));
                exit(1);
            }
        }
        $n_written++;
        if (is_null($first_written)) { $first_written = $d->_id; }
        $last_written = $d->_id;

        if ($n_written % 250 == 0){ printf("  %s days...".PHP_EOL, number_format($n_written)); }
    }

    print(PHP_EOL."  sample".PHP_EOL);
    foreach ($samples as $s){ print($s.PHP_EOL); }

    print(PHP_EOL.str_repeat("-", 64).PHP_EOL);
    printf("  days with blocks        %s".PHP_EOL, number_format($n_examined));
    printf("  already measured, kept  %s".PHP_EOL, number_format($n_skipped_present));
    printf("  no CHAINSTATS row       %s%s".PHP_EOL, number_format($n_no_row),
        $n_no_row > 0 ? "   <- run the metrics loader's rebuild first" : "");
    printf("  %s  %s%s".PHP_EOL,
        $do_write ? "WRITTEN                " : "would be written       ",
        number_format($n_written),
        is_null($first_written) ? "" : sprintf("   (%s .. %s)",
            date("Y-m-d", $first_written), date("Y-m-d", $last_written)));

    if (!$do_write && $n_written > 0){
        print(PHP_EOL."  Nothing was written. Re-run with --yes to apply.".PHP_EOL);
    }
    print(PHP_EOL);
