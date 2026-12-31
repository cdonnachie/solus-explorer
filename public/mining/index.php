<?php
  include_once __DIR__ . '/../../lib/common.php';
  require __DIR__ . '/../../settings.php';
  global $settings;
  include_once __DIR__ . '/../../lib/explorerDb.php';
  include_once __DIR__ . '/../../lib/explorerUi.php';
  include_once __DIR__ . '/../../lib/explorerRpc.php';
  include_once __DIR__ . '/../../lib/timeTracker.php';
  $apt = new TimeTracker;
  $apt->createTimer("total",0);
  $tt = new TimeTracker;
  $tt->createTimer("pageTotal",0);
  $cip = ui_GetUserIpAddress();

  global $rpc;
  global $dbm;
  date_default_timezone_set($settings["timezone"]);
  $precision = (int)$settings["default_precision"];
   

  global $csp_nonce;
  $csp_nonce = random_hex(8);

  if (isset($_GET['mn'])){
    $mn = strtr(sanitizeInput('mn',"GET"),"_"," ");
    $mn_str = "?mn=".$mn;
  } 

  global $description;
  $description = ui_getCoinName()." mining: hashrate, difficulty, block reward and winners.";
  global $keywords;
  $keywords = $settings["title"].", mining, winners, mining rewards, block rewards, block subsidy, hashrate, network hashrate, difficulty, mining difficulty"; 
  global $title;
  $title = ui_getCoinName()." Mining | Hashrate, Difficulty & Rewards";
    global $page_name;
  $page_name = $settings["title"]." - Mining";
  global $page_id;
  $page_id = "Mining";

  // get data from database
  $data = ui_GetMiningData();

  // get rpc block height to see whether the node is synced
  $tt->createTimer('getRpcBlockCount',1);
  $rpc_bc = getRpcBlockCount();
  $tt->stopTimer('getRpcBlockCount');
  if ($data->last_block->number < ($rpc_bc - $settings["maturity"]) || $rpc_bc == -1) { $bcs = false; } else { $bcs = true; }

  /* One Hashrate & Difficulty chart per proof-of-work algorithm on a chain that
     mines with more than one, because their hashrates are nowhere near the same
     scale: Avian's MinotaurX runs around 12 kH/s against X16RT's 250 MH/s, so
     plotting both against one linear axis draws MinotaurX flat along the bottom
     and tells the reader nothing. One chart could only be made legible by lying
     about one of them, and a chart per algorithm costs nothing but height.

     A single-algorithm chain gets exactly the one chart it always had, built
     from the same series and the same ids. */
  $hd_charts = array();
  if (isset($data->aggregates->algorithms) && count($data->aggregates->algorithms) > 0){
      /* The tiles already worked out what SI prefix each algorithm's figures
         want; the axis ticks use the same one, so a chart and the tile above it
         cannot disagree about whether a number is megahashes or kilohashes. */
      $hd_hr_dims = array();
      $hd_df_dims = array();
      if (isset($data->hashrate->algorithms)){
          foreach ($data->hashrate->algorithms as $hd_a){ $hd_hr_dims[ui_AlgoMetricKey($hd_a->name)] = $hd_a->dimension; }
      }
      if (isset($data->difficulty->algorithms)){
          foreach ($data->difficulty->algorithms as $hd_a){ $hd_df_dims[ui_AlgoMetricKey($hd_a->name)] = $hd_a->dimension; }
      }
      foreach ($data->aggregates->algorithms as $hd_a){
          array_push($hd_charts, array(
              "id"         => "lcHashrateDiff_".$hd_a->key,
              "var"        => "hdChart_".$hd_a->key,
              "title"      => $hd_a->name,
              "inherited"  => (isset($hd_a->inherited) && $hd_a->inherited),
              "hashrate"   => $hd_a->hashrate,
              "difficulty" => $hd_a->difficulty,
              "hr_dim"     => isset($hd_hr_dims[$hd_a->key]) ? $hd_hr_dims[$hd_a->key] : "",
              "df_dim"     => isset($hd_df_dims[$hd_a->key]) ? $hd_df_dims[$hd_a->key] : ""));
      }
  } else {
      array_push($hd_charts, array(
          "id"         => "lcHashrateDiff",
          "var"        => "hdChart",
          "title"      => "",
          "inherited"  => false,
          "hashrate"   => $data->aggregates->hashrate,
          "difficulty" => $data->aggregates->difficulty,
          "hr_dim"     => $data->hashrate->dimension,
          "df_dim"     => $data->difficulty->dimension));
  }

  $tt->createTimer("include_header",1);
  include_once __DIR__ . '/../includes/header.php';
  $tt->stopTimer("include_header");
?>
  <!--Main layout-->
  <main>

    <div id="content" class="container-fluid">

      <!--Section: Button icon-->
      <section>
        <!--Grid row-->
          <div class="row">
            <!--Grid column I-->
            <div class="col-xl-3 col-lg-3 col-md-6 col-sm-12 flex-col">
              <!--Last Card-->
                <div class="card col-12 mb-4">

                  <!--Card Data-->
                  <div class="row pr-3 pl-3">
                    <div class="col-md-3 col-3 text-left">
                      <a type="button" class="btn-floating btn-md primary-color btn-fl-color accent-2 ml-0" ><i class="fas icons-pike card-icon-text" aria-hidden="true"></i></a>
                    </div>

                    <div class="col-md-9 col-9 text-right">
                      <h2 id="lmrText" class="ml-1 mt-3 h2-responsive mb-0 font-weight-bold <?php if (!$bcs) { echo "grey-text";} ?>">
                        <?php echo $data->last_block->pow_reward->whole.".<small>".$data->last_block->pow_reward->fraction; ?></small>
                      </h2>
                      <p class="font-small h4-responsive primary-text">LAST BLOCK MINING REWARD (<?php echo $settings["coin_symbol"]?>)</p>
                    </div>
                  </div>
                  <!--/.Card Data-->

                  <!--Card content-->
                  <div class="row my-0 pr-3 pl-3">
                    <div class="mb-2 col-12 text-right">
                      <span class="font-small pr-3 h6-responsive grey-text">Last Block Reward (<?php echo $settings["coin_symbol"]?>)</span>
                      <span id="lbrText"  class="font-small font-up m-0 h6-responsive font-weight-bold <?php if (!$bcs) { echo "grey-text";} else { echo "dark-grey-text"; } ?>">
                        <?php echo $data->last_block->block_reward->whole.".".$data->last_block->block_reward->fraction; ?>
                      </span>
                    </div>
                  </div>
                  <!--/.Card content-->

                </div>
              <!--/.Block Height Card-->
            </div>
            <!--/.Grid column I-->

            <!--Grid column II-->
            <div class="col-xl-3 col-lg-3 col-md-6 col-sm-12 flex-col">    
              <!--Average Card-->
              <div class="card col-12 mb-4">

                <!--Card Data-->
                <div class="row pr-3 pl-3">
                  <div class="col-md-3 col-3 text-left">
                    <a type="button" class="btn-floating btn-md primary-color btn-fl-color accent-2 ml-0" ><i class="fas fa-spinner card-icon-text" aria-hidden="true"></i></a>
                  </div>

                  <div class="col-md-9 col-9 text-right">
                    <h2 id="amrText" class="ml-1 mt-3 h2-responsive mb-0 font-weight-bold <?php if (!$bcs) { echo "grey-text";} ?>">
                      <?php echo $data->average->pow_reward->whole.".<small>".$data->average->pow_reward->fraction; ?></small>
                    </h2>
                    <p class="font-small h4-responsive primary-text">24H AVERAGE MINING REWARD (<?php echo $settings["coin_symbol"]?>)</p>
                  </div>
                </div>
                <!--/.Card Data-->

                <!--Card content-->
                <div class="row my-0 pr-3 pl-3">
                  <div class="mb-2 col-12 text-right">
                    <span class="font-small pr-3 h6-responsive grey-text">24H Average Block Reward (<?php echo $settings["coin_symbol"]?>)</span>
                    <span id="abrText" class="font-small font-up m-0 h6-responsive font-weight-bold <?php if (!$bcs) { echo "grey-text";} else { echo "dark-grey-text"; } ?>">
                      <?php echo $data->average->block_reward->whole.".".$data->average->block_reward->fraction; ?>
                    </span>
                  </div>
                </div>
                <!--/.Card content-->

              </div>
              <!--/.Average Blocks Card-->
            
            </div>
            <!--/.Grid column II-->

            <!--Grid column I-->
            <div class="col-xl-3 col-lg-3 col-md-6 col-sm-12 flex-col">
              <!--Last Card-->
                <div class="card col-12 mb-4">

                  <!--Card Data-->
                  <div class="row pr-3 pl-3">
                    <div class="col-md-3 col-3 text-left">
                      <a type="button" class="btn-floating btn-md primary-color btn-fl-color accent-2 ml-0" ><i class="fas fa-hashtag card-icon-text" aria-hidden="true"></i></a>
                    </div>

                    <div class="col-md-9 col-9 text-right">
                    <?php
                      /* A chain mining with two algorithms has two hashrates and
                         no single one of them is "the" network hashrate, so the
                         tile carries both. Empty on every other chain, which then
                         draws the one big number it always drew. */
                      $hr_algo_rows = ui_AlgoFigureRows($data->hashrate, "hrAlgo", "H/s", !$bcs);
                    ?>
                    <?php if ($hr_algo_rows !== "") { ?>
                    <div class="mt-2 mb-0"><?php echo $hr_algo_rows; ?></div>
                    <p class="font-small h4-responsive primary-text mb-2">HASHRATE</p>
                    <?php } else { ?>
                    <h2 id="hrText" class="ml-1 mt-3 mb-0 h2-responsive font-weight-bold <?php if (!$bcs) { echo "grey-text";} ?>">
                      <?php echo $data->hashrate->value->whole."."; ?><small><?php echo $data->hashrate->value->fraction; ?></small>
                    </h2>
                    <p class="font-small h4-responsive primary-text"><?php echo "HASHRATE (<span id='hrDim'>".$data->hashrate->dimension."</span>H/s)"; ?></p>
                    <?php } ?>
                    </div>
                  </div>
                  <!--/.Card Data-->

                </div>
              <!--/.Block Height Card-->
            </div>
            <!--/.Grid column I-->

            <!--Grid column II-->
            <div class="col-xl-3 col-lg-3 col-md-6 col-sm-12 flex-col">    
              <!--Average Card-->
              <div class="card col-12 mb-4">

                <!--Card Data-->
                <div class="row pr-3 pl-3">
                  <div class="col-md-3 col-3 text-left">
                    <a type="button" class="btn-floating btn-md primary-color btn-fl-color accent-2 ml-0" ><i class="fas fa-cogs card-icon-text" aria-hidden="true"></i></a>
                  </div>

                  <div class="col-md-9 col-9 text-right">
                    <?php
                      /* Difficulty is per algorithm too: getdifficulty answers for
                         whichever one -powalgo names, so one number here was half
                         the picture beside a hashrate that was the other half. */
                      $df_algo_rows = ui_AlgoFigureRows($data->difficulty, "difAlgo", "", !$bcs);
                    ?>
                    <?php if ($df_algo_rows !== "") { ?>
                    <div class="mt-2 mb-0"><?php echo $df_algo_rows; ?></div>
                    <p class="font-small h4-responsive primary-text mb-2">DIFFICULTY</p>
                    <?php } else { ?>
                    <h2 id="difText" class="ml-1 mt-3 mb-0 h2-responsive font-weight-bold <?php if (!$bcs) { echo "grey-text";} ?>">
                      <?php echo $data->difficulty->value->whole."."; ?><small><?php echo $data->difficulty->value->fraction; ?></small>
                    </h2>
                    <p class="font-small h4-responsive primary-text"><?php 
                      $dimension = empty($data->difficulty->dimension) ? "" : "(".$data->difficulty->dimension.")";
                      echo "DIFFICULTY <span id='difDim'>".$dimension."</span>"; 
                      ?></p>
                    <?php } ?>
                  </div>
                </div>
                <!--/.Card Data-->

              </div>
              <!--/.Average Blocks Card-->
            
            </div>
            <!--/.Grid column II-->
          </div>
        <!--/.Grid row-->

        <!--Grid row-->
          <?php foreach ($hd_charts as $hd_ix => $hd_c) { ?>
          <div class="row">
            <div class="col-md-12">
              <div class="card col-12 px-0 mb-4">
                <div class="card-header card-header primary-color card-header-text py-2">
                  <span class="h6 h6-responsive">Hashrate &amp; Difficulty (Last 7 Days)<?php
                    if ($hd_c["title"] !== "") {
                      echo " &mdash; ".htmlspecialchars($hd_c["title"], ENT_QUOTES, "UTF-8");
                    }
                  ?><span>
                </div>
                <!--Card content-->
                <div class="row my-0 pr-3 pl-3" style="min-height:336px;">
                  <div class="my-3 col-12 text-right">
                    <div class="chart-container w-100 text-center p-0 m-0" id="hashdiffContainer<?php echo $hd_ix == 0 ? "" : $hd_ix; ?>" style="height:302px;">
                      <canvas id="<?php echo $hd_c["id"]; ?>"></canvas>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <?php } ?>
        <!--/.Grid row-->

        <!--Grid row-->
        <div class="row">
          <!--Grid column I-->
            <div class="col-xl-6 col-lg-6 col-md-12 flex-col">
                <!--Base Chart Card-->
                <div class="card col-12 px-0 mb-4">

                  <div class="card-header card-header primary-color card-header-text  py-2">
                    <span class="h6 h6-responsive">Mining Reward Per Block (24H)</span>
                  </div>

                  <!--Card content-->
                  <div class="row my-0 px-3" style="min-height:336px;">
                    <div class="my-3 col-12">
                      <div class="chart-container w-100 text-center p-0 m-0" id="rewardsContainer" style="min-height:302px;">
                        <canvas id="scMiningRewards" height="300px"></canvas>
                      </div>
                    </div>
                  </div>
                  <!--/.Card content-->
                </div>
                <!--/.Block Spacing Chart Card-->
            </div>
          <!--/.Grid column I-->

          <!--Grid column II-->
            <div class="col-xl-6 col-lg-6 col-md-12 flex-col">
              <!--stdDev Chart Card-->
                <div class="card col-12 px-0 mb-4">

                  <div class="card-header primary-color card-header-text  py-2">
                    <span class="h6 h6-responsive">Top Miners (24H)</span>
                  </div>
                    <div class="row my-0 px-3" style="min-height:336px;">
                      <div class="my-3 col-12 flex-col">
                          <!--<div class="col-12 h6 h6-responsive text-center text-primary p-3">BLOCKS FOUND</div> -->
                          <div class="chart-container w-100 text-center" id="blocksContainer" style="min-height:302px;">
                            <canvas id="dcBlockDistr" height="300px"></canvas>
                          </div>
                    </div>
                  </div>
                </div>
              <!--/.Base Dist Chart Card-->
            </div>
          <!--/.Grid column II-->
        </div>
        <!--/.Grid row-->

      </section>
      <!--/Section: Button icon-->

      <?php 
        $minersTableConstantHeight = 
          // search header
          48.38 +
          // table header
          37.25 +
          // table footer
          71.75 + 
          // padding top
          17.5 +
          // padding bottom
          17.5;

        $minersTableRows = isset($data->miners) ? count( array($data->miners) ) : 0;
        $minersTableRowsHeight = $minersTableRows * 27.11;
        $minersTableHeightStyle = $minersTableRows > 0 ? "style=\"min-height:".($minersTableConstantHeight+$minersTableRowsHeight)."px;\"" : "";
      ?>
      <?php
        /* Multi-algorithm chains only. ui_CreateMiningCache() leaves pow_algos empty for
           every chain that does not configure settings["pow_algos"], and the isset()
           also covers a cache document written before this field existed -- that one
           rebuilds within two minutes, and until it does the card is simply absent. */
        $pow_algos = isset($data->pow_algos) ? (array)$data->pow_algos : array();
        if (count($pow_algos) > 0) :
      ?>
      <!--Section: Algorithm split-->
      <section>
        <div class="row">
          <div class="col-md-12 mb-4">
            <div class="card">
              <div class="card-header card-header primary-color card-header-text  py-2 text-left">
                <span class="h6 h6-responsive "><i class="fas fa-cogs mr-1" aria-hidden="true"></i> Algorithm Split (24H)</span>
              </div>
              <div class="card-body table-responsive text-nowrap col-12">
                <table class="table table-hover table-striped table-bordered table-sm mb-0" cellspacing="0" width="100%">
                  <thead>
                    <tr class="table-secondary text-center">
                      <th class="th-sm">Algorithm</th>
                      <th class="th-sm">Blocks</th>
                      <th class="th-sm">Share</th>
                    </tr>
                  </thead>
                  <tbody>
                  <?php foreach ($pow_algos as $pa) : if (!is_object($pa)) { continue; } ?>
                    <tr class="text-center">
                      <td><?php
                            /* The same badge the blocks list uses, so the colour here
                               teaches the colour there. Falls back to the plain name if
                               a cache document predates the badge field. */
                            $pa_name  = htmlspecialchars($pa->name, ENT_QUOTES, "UTF-8");
                            $pa_badge = isset($pa->badge) ? ui_GetPowAlgoBadgeClass($pa->name) : "";
                            echo $pa_badge === ""
                                ? '<span class="font-weight-bold">'.$pa_name.'</span>'
                                : '<span class="blocklist-algo badge '.$pa_badge.'">'.$pa_name.'</span>';
                          ?></td>
                      <td><?php echo number_format((int)$pa->blocks); ?></td>
                      <td><?php echo number_format((float)$pa->percent, 1); ?>%</td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </section>
      <!--/Section: Algorithm split-->
      <?php endif; ?>

      <?php
        /* Chains that step difficulty between regimes only. ui_CreateMiningCache()
           leaves difficulty_bands empty for every chain that does not configure
           settings["difficulty_bands"], and the isset() also covers a cache document
           written before this field existed -- that one rebuilds within two minutes,
           and until it does the card is simply absent.

           Heading and footnote are operator text. What a band means is the chain's
           business: a sentence explaining a reset ladder says nothing useful about a
           chain banded some other way, and the counts here swing hard when a ladder
           falls inside the seven-day window, which is worth a line the operator can
           reword without a deploy. */
        $diff_bands = isset($data->difficulty_bands) ? (array)$data->difficulty_bands : array();
        if (count($diff_bands) > 0) :
          $dbnd_title = ui_GetDifficultyBandsLabel("title", "Difficulty Split");
          $dbnd_note  = ui_GetDifficultyBandsLabel("note", "");
      ?>
      <!--Section: Difficulty bands-->
      <section>
        <div class="row">
          <div class="col-md-12 mb-4">
            <div class="card">
              <div class="card-header card-header primary-color card-header-text  py-2 text-left">
                <span class="h6 h6-responsive "><i class="fas fa-layer-group mr-1" aria-hidden="true"></i> <?php echo h($dbnd_title); ?></span>
              </div>
              <div class="card-body table-responsive text-nowrap col-12">
                <table class="table table-hover table-striped table-bordered table-sm mb-0" cellspacing="0" width="100%">
                  <thead>
                    <tr class="table-secondary text-center">
                      <th class="th-sm">Band</th>
                      <th class="th-sm">24H</th>
                      <th class="th-sm">7 Days</th>
                    </tr>
                  </thead>
                  <tbody>
                  <?php foreach ($diff_bands as $bd) : if (!is_object($bd) || !isset($bd->name)) { continue; } ?>
                    <tr class="text-center">
                      <td><?php
                            /* The same badge treatment the algorithm split uses, so a
                               colour learned on one card reads on the other. Falls back
                               to the plain name if a cache document predates the field. */
                            $bd_name  = h($bd->name);
                            $bd_badge = isset($bd->badge) ? ui_GetDifficultyBandBadgeClass($bd->name) : "";
                            echo $bd_badge === ""
                                ? '<span class="font-weight-bold">'.$bd_name.'</span>'
                                : '<span class="blocklist-algo badge '.$bd_badge.'">'.$bd_name.'</span>';
                          ?></td>
                      <td><?php echo number_format((int)(isset($bd->blocks_24h) ? $bd->blocks_24h : 0)); ?>
                          <span class="grey-text small">(<?php echo number_format((float)(isset($bd->percent_24h) ? $bd->percent_24h : 0), 1); ?>%)</span></td>
                      <td><?php echo number_format((int)(isset($bd->blocks_7d) ? $bd->blocks_7d : 0)); ?>
                          <span class="grey-text small">(<?php echo number_format((float)(isset($bd->percent_7d) ? $bd->percent_7d : 0), 1); ?>%)</span></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <?php if ($dbnd_note !== "") : ?>
              <?php /* Its own card-body, outside the table's. That one carries
                       text-nowrap so the columns hold their shape, and a sentence
                       of prose inside it would run off the card instead of wrapping. */ ?>
              <div class="card-body py-2">
                <p class="font-small grey-text mb-0"><?php echo h($dbnd_note); ?></p>
              </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>
      <!--/Section: Difficulty bands-->
      <?php endif; ?>

      <?php
        /* Pool attribution for the last 24 h. The cache holds raw coinbase tags and
           nothing else: the names are applied here, at render, so renaming a pool on
           the Labels page shows on the next page view rather than the next loader
           run. An empty list means a cache document written before this field
           existed -- it rebuilds within two minutes, and until then the card is
           simply absent, the same way the algorithm card behaves. */
        $pool_rows  = ui_mergePoolRows(isset($data->pools) ? $data->pools : array());
        $pool_total = 0;
        foreach ($pool_rows as $pr) { $pool_total += $pr->blocks; }
        if ($pool_total > 0) :
          /* Ten slices and a remainder. Past that the legend is longer than the
             chart and tells the reader less than the table beside it. */
          $pc_labels = array(); $pc_values = array(); $pc_colors = array();
          $pc_other = 0; $pc_i = 0;
          foreach ($pool_rows as $pr) {
            if ($pc_i < 10) {
              $pc_labels[] = ($pr->label === "") ? "Not tagged" : $pr->label;
              $pc_values[] = $pr->blocks;
              /* A slice takes the colour of the badge beside it, so the chart and
                 the table can be read against each other. Everything with no pool
                 name takes the one grey, which turns the doughnut into how much of
                 the window is attributed and how much is still waiting. */
              $pc_colors[] = ($pr->color === "") ? ui_poolGrey() : $pr->color;
            } else { $pc_other += $pr->blocks; }
            $pc_i++;
          }
          if ($pc_other > 0) {
            $pc_labels[] = "Other"; $pc_values[] = $pc_other; $pc_colors[] = "#898781";
          }

          /* The table is capped for the same reason, and it matters more here. Every
             tag no pattern matches stands as its own row, and a pool whose tag ends
             in a per-block extranonce produces one row per block -- so on a chain
             where nothing has been named yet this table would be as long as the
             window, roughly a row a minute. The remainder collapses into one row
             that says how many tags it covers. Naming the pools is what shortens
             the table, and the admin Labels page lists the tags to name. */
          $PL_MAX  = 25;
          $pt_rows = array_slice($pool_rows, 0, $PL_MAX);
          $pt_rest = array_slice($pool_rows, $PL_MAX);
          $pt_rest_blocks = 0; $pt_rest_coins = @cdec(0);
          foreach ($pt_rest as $pr) { $pt_rest_blocks += $pr->blocks; $pt_rest_coins += $pr->coins; }
      ?>
      <!--Section: Blocks by pool-->
      <section>
        <div class="row">
          <div class="col-md-12 mb-4">
            <div class="card">
              <div class="card-header card-header primary-color card-header-text  py-2 text-left">
                <span class="h6 h6-responsive "><i class="fas fa-industry mr-1" aria-hidden="true"></i> Blocks by Pool (24H)</span>
              </div>
              <div class="card-body">
                <div class="row">
                  <div class="col-12 col-lg-5 mb-3 mb-lg-0">
                    <canvas id="dcPoolDistr" height="300px"></canvas>
                  </div>
                  <div class="col-12 col-lg-7 table-responsive text-nowrap">
                    <table class="table table-hover table-striped table-bordered table-sm mb-0" cellspacing="0" width="100%">
                      <thead>
                        <tr class="table-secondary text-center">
                          <th class="th-sm text-left">Pool</th>
                          <th class="th-sm">Blocks</th>
                          <th class="th-sm">Share</th>
                          <th class="th-sm">Coins (<?php echo h($settings["coin_symbol"]); ?>)</th>
                        </tr>
                      </thead>
                      <tbody>
                      <?php foreach ($pt_rows as $pr) :
                              $pr_coins = splitFloat(@cmdec($pr->coins), $precision, $precision); ?>
                        <tr class="text-center">
                          <td class="text-left"><?php
                                /* A named pool gets the badge; an unnamed tag shows
                                   raw with the whole of it on hover, which is what
                                   tells the operator what to add on the Labels page. */
                                if ($pr->named) {
                                  echo "<span class='badge'".ui_poolBadgeStyle($pr->color)." title='".h(implode(", ", $pr->tags))."'>".h($pr->label)."</span>";
                                } else if ($pr->label === "") {
                                  echo "<span class='grey-text'>Not tagged</span>";
                                } else {
                                  echo "<span class='grey-text small' title='".h($pr->tag)."'>".h($pr->label)."</span>";
                                }
                              ?></td>
                          <td><?php echo number_format($pr->blocks); ?></td>
                          <td><?php echo number_format(100 * $pr->blocks / $pool_total, 1); ?>%</td>
                          <td class="text-right"><?php echo $pr_coins->whole.".<small>".$pr_coins->fraction."</small>"; ?></td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if (count($pt_rest) > 0) :
                              $pt_rest_split = splitFloat(@cmdec($pt_rest_coins), $precision, $precision); ?>
                        <tr class="text-center">
                          <td class="text-left"><span class="grey-text">Other<?php
                                echo " &mdash; ".number_format(count($pt_rest))." more tag".(count($pt_rest) == 1 ? "" : "s"); ?></span></td>
                          <td><?php echo number_format($pt_rest_blocks); ?></td>
                          <td><?php echo number_format(100 * $pt_rest_blocks / $pool_total, 1); ?>%</td>
                          <td class="text-right"><?php echo $pt_rest_split->whole.".<small>".$pt_rest_split->fraction."</small>"; ?></td>
                        </tr>
                      <?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>
      <!--/Section: Blocks by pool-->
      <?php endif; ?>

      <section>
        <div class="row">
          <div class="col-md-12 mb-4">
            <div class="card">
              <div class="card-header card-header primary-color card-header-text  py-2 text-left">
                <span class="h6 h6-responsive "><i class="fas icons-pike mr-1" aria-hidden="true"></i> Top Miners List</span>
              </div>
              <div class="card-body table-responsive text-nowrap col-12" <?php echo $minersTableHeightStyle; ?> >
                <table id="dtWinnerList" class="table table-hover table-striped table-bordered table-sm " cellspacing="0" width="100%">
                  <thead>
                  </thead>
                </table>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!--Section: Blocks DataTable-->
      <section>
        <div class="row">
          <div class="col-12">
            <!--Masternode List Card-->
            <div class="card">
              <div class="card-header card-header primary-color card-header-text  py-2 text-left">
                <span class="h6 h6-responsive "><i class="fas fa-cubes mr-1" aria-hidden="true"></i> Block List</span>
              </div>

              <!--Card content-->
              <div class="card-body table-responsive text-nowrap">
                <table id="dtBlockList" class="table table-hover table-striped table-bordered table-sm " cellspacing="0" width="100%">
                  <thead>
                    <tr class="table-secondary text-center">
                      <th class="th-sm">Timestamp <?php if (isset($settings["timezone"])) { echo "[".$settings["timezone"]."]";} ?></th>
                      <th class="th-sm">Height</th>
                      <th class="th-sm">Block Hash</th>
                      <th class="th-sm">Winner</th>
                      <th class="th-sm">Block Reward</th>
                      <th class="th-sm">Fee Amount</th>
                      <th class="th-sm">Winner Reward</th>
                    </tr>
                  </thead>
                </table>
              </div>
              <!--/.Card content-->
            </div>
            <!--/.Masternode List Card-->
            
          </div>      
        </div>
      </section>
      <!--/Section: Blocks DataTable-->

    </div>
</main>
<!--/Main layout-->

<script  nonce="<?php echo $csp_nonce;?>" type='text/javascript'>
  $(document).ready(function() {
    Chart.defaults.global.defaultFontSize = 11;
    let blocksTable;
    let minersTable;

    // hashrate & difficulty chart -- one per proof-of-work algorithm; see the
    // $hd_charts note at the top of this file for why they are not one chart
    <?php foreach ($hd_charts as $hd_c) { ?>
    const ctx_<?php echo $hd_c["var"]; ?> = document.getElementById('<?php echo $hd_c["id"]; ?>').getContext('2d');
    const <?php echo $hd_c["var"]; ?> = new Chart(ctx_<?php echo $hd_c["var"]; ?>, {
      type: 'line',
      data: {
        spanGaps: true,
        labels: [
          <?php  
            foreach($data->aggregates->timestamps as $n=>$a){
              echo "'" . $a . "',";
            } 
          ?>
        ],
        datasets: [{
          label: 'Hashrate',
          yAxisID: 'yA',
          fill: false,
          data: [
            <?php  
              foreach ($hd_c["hashrate"] as $n=>$m){
                echo "'" . $m . "',";
              } 
            ?>
          ],
          borderColor: '<?php echo hex2rgba(getNamedColor("primary"),0.7); ?>',
          backgroundColor: '<?php echo hex2rgba(getNamedColor("primary"),0.6); ?>',
          borderWidth: 2,
          pointRadius: 0,
          pointHoverRadius: 3,
        }, {
          label: 'Difficulty',
          yAxisID: 'yB',
          fill: false,
          data: [
            <?php  
              foreach ($hd_c["difficulty"] as $n=>$m){
                echo "'" . $m . "',";
              } 
            ?>
          ],
          borderColor: '<?php echo hex2rgba(getNamedColor("info"),0.7); ?>',
          backgroundColor: '<?php echo hex2rgba(getNamedColor("info"),0.6); ?>',
          borderWidth: 2,
          pointRadius: 0,
          pointHoverRadius: 2,
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        spanGaps: true,
        animation: {
          duration: 0,
        },
        scales: {
          yAxes: [{
            id: 'yA',
            type: 'linear',
            position: 'left',
            gridLines: {
              // color: '<?php echo hex2rgba(getNamedColor("primary"),0.25); ?>',
              display: false
            },
            scaleLabel: {
              labelString: 'Hashrate (H/s)',
              display: true
            },
            ticks: {
              beginAtZero: true,
              callback: function(label, index, labels){
                return normalizeToScale(label, '<?php echo $hd_c["hr_dim"]; ?>',1)+'<?php echo $hd_c["hr_dim"]; ?>';
              }
            }
          },{
            id: 'yB',
            type: 'linear',
            position: 'right',
            gridLines: {
              // color: '<?php echo hex2rgba(getNamedColor("info"),0.25); ?>',
              display: false
            },
            scaleLabel: {
              labelString: 'Difficulty',
              display: true
            },
            ticks: {
              beginAtZero: true,
              callback: function(label, index, labels){
                return normalizeToScale(label, '<?php echo $hd_c["df_dim"]; ?>',1)+'<?php echo $hd_c["df_dim"]; ?>';
              }
            }
          }],
        },
        tooltips: {
          mode: 'x',
          callbacks: {
            label: function(tooltipItem, data) {
              if (tooltipItem.datasetIndex == 0){
                var scale = '<?php echo $hd_c["hr_dim"];?>';
              } else if (tooltipItem.datasetIndex == 1){
                var scale = '<?php echo $hd_c["df_dim"];?>';
              }
              var datasetLabel = data.datasets[tooltipItem.datasetIndex].label || '';
              return datasetLabel + '  ' + normalizeToScale(tooltipItem.yLabel, scale, 3) + scale;
            }
          }
        },
      },
    });
    <?php } ?>

    // mining reward chart
    const ctxSc = document.getElementById('scMiningRewards').getContext('2d');
    const mrChart = new Chart.Scatter(ctxSc, {
      data: {
        spanGaps: false,
        datasets: [{
          label: "PoW Blocks",
          fill: false,
          borderColor: '<?php echo hex2rgba(getChartColorArray(1)[0],0.7); ?>',
          backgroundColor: '<?php echo hex2rgba(getChartColorArray(1)[0],0.6); ?>',
          pointRadius: 2,
          pointHoverRadius: 3,
          data: [ 
            <?php 
              foreach ($data->reward_per_block->pow as $n=>$r){
                echo "{x:" . ($n) . ",y:" . ($r). "},";
              }
            ?>
          ],
        },{
          label: "Non-PoW Blocks",
          fill: false,
          hidden: true,
          borderColor: '<?php echo hex2rgba(getNamedColor("secondary"),0.6); ?>',
          backgroundColor: '<?php echo hex2rgba(getNamedColor("secondary"),0.5); ?>',
          pointRadius: 2,
          pointHoverRadius: 3,
          data: [ 
            <?php 
              foreach ($data->reward_per_block->non_pow as $n=>$r){
                echo "{x:" . ($n) . ",y:" . ($r). "},";
              }
            ?>
          ],
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        spanGaps: true,
        animation: {
          duration: 0,
        },
        legend:{
          display: <?php if($data->reward_per_block->non_pow_blocks>0){ echo 'true';}else{ echo 'false';} ?>,
          position: 'top',
        },
        tooltips: {
          callbacks: {
            label: function(tooltipItem, data) {
              var i = tooltipItem.index;
              return 'Block ' + tooltipItem.xLabel + ': ' + tooltipItem.yLabel.toFixed(<?php echo $precision; ?>) + ' <?php echo $settings["coin_symbol"]; ?>';
            }
          }
        },
        scales: {
          xAxes: [{
            type: 'linear',
            position: 'bottom',
            scaleLabel: {
              labelString: 'Block Height',
              display: true,
            },
            ticks:{
              precision:0,
              callback: function(value, index, values) {
              return value.toFixed(0);
              }
            },
          }],
          yAxes: [{
            scaleLabel: {
              labelString: 'Mining Reward (<?php echo $settings['coin_symbol']?>)',
              display: true
            },
            ticks: {
              beginAtZero: true,
            },
          }]
        }
      },
    });

    <?php if ($pool_total > 0) : ?>
    // blocks by pool (doughnut)
    const ctxPool = document.getElementById('dcPoolDistr').getContext('2d');
    const poolChart = new Chart(ctxPool, {
      type: 'doughnut',
      data: {
        labels: <?php echo json_encode($pc_labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        datasets: [{
          data: <?php echo json_encode($pc_values); ?>,
          backgroundColor: <?php echo json_encode($pc_colors, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
          borderColor: '#ffffff',
          borderWidth: 2,
          hoverBorderWidth: 2,
          hoverBorderColor: '#ffffff',
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 0 },
        legend: { display: true, position: 'bottom' },
        tooltips: {
          callbacks: {
            label: function(tooltipItem, data) {
              var i = tooltipItem.index;
              return data.labels[i] + ': ' + data.datasets[0].data[i] + ' blocks (' + ( 100*data.datasets[0].data[i]/<?php echo (int)$pool_total; ?> ).toFixed(1) + '%)';
            }
          }
        }
      }
    });
    <?php endif; ?>

    // top miners chart (doughnut)
    const ctxDn = document.getElementById('dcBlockDistr').getContext('2d');
    const dnChart = new Chart(ctxDn, {
      type: 'doughnut',
      data: {
        labels: <?php echo json_encode($data->pie_chart->labels); ?>,
        datasets: [{
          data: <?php echo json_encode($data->pie_chart->values); ?>,
          backgroundColor: [<?php echo getChartColors(count($data->pie_chart->labels)-1,1); ?>],
          hoverBorderWidth: 1,
          hoverBorderColor: [<?php echo getChartColors(count($data->pie_chart->labels)-1,1); ?>],
        }]
      },
      options: {
        responsive: true,        
        maintainAspectRatio: false,
        animation: {
          duration: 0,
        },
        legend: {
          display: true,
          position: 'bottom',
        },
        tooltips: {
          callbacks: {
            label: function(tooltipItem, data) {
              var i = tooltipItem.index;
              return data.labels[i] + ': '+ data.datasets[0].data[i] + ' blocks (' + ( 100*data.datasets[0].data[i]/<?php echo $data->total->blocks; ?> ).toFixed(1) + '%)';
            }
          }
        }
      }
    });

    // Miners Datatable
    minersTable = $('#dtWinnerList').DataTable({
      "paging":true,
      "pageLength": 20,
      "scrollX": true,
      "pagingType": "full",
      "processing": false,
      "stateSave": true,
      "language": {
          "processing": "Loading list..."
      },
      "deferRender": true,
      "columns":[
        {"title": "Miner", "className": "text-left"},
        {"title": "Pool", "className": "text-left"},
        {"title": "Found Blocks"},
        {"title": "Earned Coins(<?php echo $settings['coin_symbol'];?>)"}
      ],
      "columnDefs": [ 
        {"targets": [2,3], "className": "th-sm text-right"},
        {"targets": "_all", "className": "blocklist-hash text-left"}
      ],
      "order": [[ 3, "desc" ]],
      "data": [
        <?php 
          foreach ($data->miners as $addr=>$miner_info) {
            if ($addr != "Other"){
              $cell = "<a class='txlist-txid text-primary' href='".h($settings["explorer_address"]."/address/?address=".$addr)."'>".h($addr)."</a>".ui_labelBadge($miner_info->alias ?? '', 'badge-info ml-1');
              /* The tag that mined most of this address's blocks. An address paid
                 by one pool has one; an address paid by several shows the dominant
                 one, which is the honest summary for a single cell. Absent on a
                 cache document written before the field existed, and the cell is
                 then a dash, like any untagged block. */
              $pool_cell = ui_poolCell(ui_dominantPoolTag($miner_info->pool_tags ?? array()));
              echo json_encode([$cell, $pool_cell, (int)$miner_info->mined_blocks, $miner_info->mined_coins->whole.".<small>".$miner_info->mined_coins->fraction."</small>"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).",";
            }
          }
        ?>
      ]
    });
    $('.dataTable thead tr').addClass('table-secondary');
    $('.dataTable thead tr th').addClass('th-sm');
    $('#dtWinnerList_length').addClass('d-none');
    $('#dtWinnerList_processing').addClass('pl-3 primary-text');

    // Blokcs Datatable
    blocksTable = $('#dtBlockList').DataTable({
      "serverSide": true,
      "ordering": false,
      "searching": false,
      "pageLength": 20,
      "scrollX": true,
      "pagingType": "full",
      "processing": false,
      "ajax": {
        "url":"<?php echo $settings["explorer_address"]; ?>/_dp/miningdp.php",
        "type": "POST",
        "dataSrc": function ( json ) {
          return json.data;
        }
      },
      "language": {
          "processing": "Loading blocks..."
      },
      "deferRender": true,
      "columnDefs": [ 
      {"targets": [4,5,6], "className": "text-right"},
      {"targets": "_all", "className": " text-center"}
      ]
    });
    $('#dtBlockList_length').addClass('d-none');
    $('#dtBlockList_processing').addClass('pl-3 primary-text');
    $('#dtBlockList_info').addClass('pt-4');

  });
</script>


<?php
  include_once __DIR__ . '/../includes/footer.php';
    $apt->stopTimer("total");
    ui_LogPageEvent($cip,"mining",(int)$apt->getDurationMicroSeconds("total"),$_REQUEST);
?>
