<?php
// Blackcoin (BLK) -- mainnet, Blackcoin More v28.x (github.com/CoinBlack/blackcoin-more).
// Copy to the repository root as settings.php. Full reference: docs/configuration.md
//
// Every chain constant below is taken from the daemon source, not from a block
// explorer, so each one is checkable:
//   src/kernel/chainparams.cpp   CMainParams -- genesis, base58 prefixes, bech32
//                                hrp, maturity, last PoW block, segwit height
//   src/chainparamsbase.cpp      CreateBaseChainParams(MAIN) -- RPC port 15715
//
// Blackcoin is proof-of-stake (PoS v3). PoW ended at block 10000
// (consensus.nLastPOWBlock), so the chain holds both kinds of block and both
// schemes are declared. There are no masternodes, no assets and no zerocoin.
    global $settings;
    $settings = [
    // Database
        "db_type"       => "mongodb",       // only mongodb is supported
        "db_protocol"   => "mongodb",       // URI scheme for the Mongo driver
        "db_host"       => "127.0.0.1",     // the Mongo host; another box on the private network is fine
        "db_port"       => 27017,
        "db_user"       => "",              // user with readWrite on db_name
        "db_pass"       => "",
        "db_name"       => "blkngexdb",
        // No "db_opts": create the user *in* blkngexdb and no authSource is needed.
        // Authorization must be enabled on the server -- db_initMongoConnection()
        // always builds a credentialed URI and cannot connect without access control.

    // Daemon RPC (must match rpcuser/rpcpassword/rpcport of the daemon)
        "rpc_protocol"  => "http",
        "rpc_host"      => "127.0.0.1",     // the blackmored host
        "rpc_port"      => "15715",         // Blackcoin mainnet RPC; P2P is 15714
        // If the daemon runs elsewhere, widen its rpcbind/rpcallowip to this host --
        // the conf in docs/installation.md binds 127.0.0.1 only. The RPC credentials
        // then cross the network in cleartext HTTP, so keep that on a private segment
        // and off any routable interface.
        "rpc_user"      => "",
        "rpc_pass"      => "",

    // Chain definition
        "genesis_block" => "000001faef25dec4fbcf906e6242621df2c183bf232f263d0ba5b101911e4563",
        // PUBKEY_ADDRESS = 25 = 0x19, which renders as a leading "B".
        "base58"        => ["nw_bytes" => "19", "prefix" => "B", "alphabet" => "123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz"],
        // Segwit activated at height 5805000; the hrp is "blk".
        "segwit"        => ["supported" => true, "bech32_prefix" => "blk", "bech32_separator" => 1],
        "coin_symbol"   => "BLK",           // ticker
        "coin_name"     => "Blackcoin",     // human-readable name
        // consensus.nCoinbaseMaturity. Note this doubles as the "synced" threshold:
        // at 64 s target spacing the explorer tolerates ~9 h of lag before a page
        // calls itself out of sync. Lower it if you want a tighter indicator.
        "maturity"      => 500,

    // Zerocoin -- Blackcoin never had it, but both keys are read unconditionally by
    // the loader (lib/loaderBlock.php), so they have to exist. Leave them alone.
        "z_supply_mark" => "zBLKsupply",
        "z_txid"        => "0000000000000000000000000000000000000000000000000000000000000000",

    // Loader
        "timezone"              => "UTC",
        "supply_chart_source"   => "coincirculation", // computed by the explorer
        // PoW for blocks 1-10000, PoS for everything after. No masternode or dev-fee
        // output in either, so neither scheme needs options.
        "block_schemes" => [
            "PoW" => [],
            "PoS" => [],
        ],
        "loader_random_delay"       => true,    // leave true when several chains share a host
        "processing_precision"      => 8,       // decimal places of amounts written to the database
        "arbitrary_precision"       => 21,      // significant digits of the Decimal type
        "market_precision"          => 8,       // decimal places of VWAP
        "storage_improvement"       => true,    // do not store movements in blocks and drop spent outputs; leave on
        // The daemon refuses reorgs deeper than 500 (consensus.nMaxReorganizationDepth),
        // so this is far more rollback data than the chain can ever ask for. Harmless.
        "rollback_depth"            => 50001,
        "loader_timeout_sec"        => 115,     // pid files older than this are treated as stale
        "pidfile_update_interval"   => 5,       // seconds between pid file refreshes
        "log_record_timeout_sec"    => 1209600, // TTL of LOADERLOG records (baked into the index)
        "calculate_chain_stats"     => true,    // daily CHAINSTATS buckets for the stats page
        "stop_on_missing_vins"      => false,   // abort on an unresolved input instead of logging it (debug aid)
        "debug_enabled"             => false,   // verbose loader output and ad-slot logging in the browser console

        // Paging and chart ceilings. These matter more here than on a young chain:
        // Blackcoin is past 6.1 M blocks with twelve years of history, so the busiest
        // addresses and the "of N entries" counts are the slow paths. Defaults shown.
        "count_cache_ttl_sec"        => 600,     // how long a row count for a paged list is reused.
        "address_chart_time_limit_ms" => 8000,   // server-side ceiling for the address movement chart query.
        "chart_retry_after_sec"      => 600,     // how long an address that exceeded that ceiling is remembered.
        "address_chart_max_moves"    => 250000,  // most movements the address chart will aggregate; it starts at the newest of these. 0 charts the whole history.

        "burn_addresses" => [               // addresses and script types whose balance counts as burned
            "nulldata",
        ],

        // Site-wide notice bar, shown above the content on every public page.
        // Wording lives here rather than in a template so it can be corrected without a
        // deploy, which matters while this is still moving.
        //
        // The chains parted at block 6,131,636 on 30 Nov 2026: 6c4cf9de... and 2eb4f5ca...
        // are both at that height and share previousblockhash abaaa1ea..., one parent with
        // two children. Confirmed against a node on the correct chain, not inferred.
        //
        // The fork branch carries MORE chainwork than the real chain - roughly 14 M BLK is
        // staking on it against 2.8 M on this one - so "longest chain" reasoning sends people
        // the wrong way, and it is the 6132000 checkpoint in Blackcoin More 28.x that keeps
        // new nodes off it. Worth saying plainly, because the fork also numbers itself 30.x
        // against the official 28.x and people read a higher number as newer.
        //
        // The link goes to the project's own fix guide rather than anything written here.
        // blackcoin.nl is one of the three domains Blackcoin's technical lead names as
        // trusted (with blackcoin.org and blackcoinmore.org), and pointing at it keeps this
        // explorer in the business of saying which chain it serves rather than giving people
        // instructions about their own keys.
        "site_notice" => [
            "enabled"   => true,
            "level"     => "danger",        // danger | warning | info
            "text"      => "Blackcoin split into two chains at block 6,131,636. This explorer "
                         . "follows the chain that Blackcoin More and the exchanges follow. The "
                         . "other branch calls itself \"Quantum Quasar\" or \"Blackcoin Core "
                         . "30.x\" and carries more chainwork, so the heavier chain is not the "
                         . "real one here. Do not import keys or seeds into a 30.x wallet or "
                         . "into any migration tool.",
            "search_hint" => "Nothing with this id exists on the chain this explorer follows. "
                         . "If your wallet showed it to you, that wallet may be on the other "
                         . "branch that split at block 6,131,636.",
            "link_text" => "Stuck on the wrong chain?",
            "href"      => "https://blog.blackcoin.nl/stuck-on-the-wrong-chain-how-to-fix-your-blackcoin-more-node/",
        ],

        // Gold Rush shadow ledger: OFF. The explorer supports it (lib/loaderShadow.php,
        // rpc_getgoldrushblock), but it needs a daemon that serves getgoldrushblock.
        // No public build does: it is absent from blackcoin-more master and from every
        // released tag through v28.4.1, and confirmed absent from the cli of a running
        // v28 daemon (12 Dec 2026). If a QuantumQuasar build ever
        // appears, this must be switched on *before* the initial sync, or be
        // backfilled with script/shadowBackfill.php.
        //"shadow_accounting" => true,
        //"shadow_config"     => ["start_height" => 0, "end_height" => null, "page_size" => 1000, "include_in_supply" => true],

    // Daemon methods
        "getinfo_method"        => "getnetworkinfo",    // Blackcoin More is Bitcoin Core 28 based
        "getchainsync_method"   => "getblockchaininfo",
        "show_private_peers"    => false,               // list peers on private ranges on /network/ and in the addnode list
        "gethashps_multiplier"  => 1.0,                 // scales getnetworkhashps

    // Peer map on /network/ -- where the chain's peers are, over a rolling window.
    // Needs an IP-to-country table: run script/create.php to add the collections,
    // then script/loaderGeoIp.php --yes to fill it, monthly from cron thereafter.
    // Off here: it is an extra collection and an extra cron entry, so it should be
    // a decision rather than a default.
        //"peer_geolocation"    => true,
        //"peer_window_hours"   => 24,                  // how far back the card looks, 1..168
        //"peer_retention_days" => 7,                   // how long a peer row outlives its last sighting
        //"geoip_sources"       => [4 => "https://...ipv4.csv", 6 => "https://...ipv6.csv"],

    // Masternodes -- Blackcoin has none. The leading "!" disables the list.
        "list_masternodes_method"   => "!listmasternodes",
        "masternode_collateral"     => 0,
        "dip2_support"              => false,
        "show_dip2"                 => false,

    // Site
        "explorer_address"  => "",          // public base URL without trailing slash; "" derives it from the request
        "cookie_domain"     => "localhost", // host name of the explorer, used for the admin cookie and canonical URLs
        "cookie_path"       => "",          // "" for a plain host
        "title"             => "Blackcoin (BLK) Block Explorer",
        "meta_keywords"     => "blackcoin, blk, proof of stake, staking, blocks, explorer, blockchain",
        "meta_description"  => "Block explorer for the Blackcoin (BLK) proof-of-stake chain: blocks, transactions, addresses, staking and statistics.",
        "is_oem"            => false,
        "about_status"      => "",          // About page: this deployment's maintenance statement; an MIT licence line is shown when empty

    // Appearance -- operator-supplied artwork lives under the gitignored local/ dirs.
        "favicon_path"      => "img/local/blk-favicon.ico", // relative to public/
        "logo_image"        => "local/blk-logo.svg",        // file in public/img/
        "logo_height"       => "",                  // CSS size, default 49px
        "logo_width"        => "",                  // CSS size, default 130px
        "theme_stylesheet"  => "local/blk-style-n.css",     // copy docs/examples/blk-style-n.css here
        "explorer_skin"     => "solus-skin",        // body class, keep as is
        "nav_image"         => "img/local/blk-navback.jpg", // side menu background
        // Gold ramp, dark to light, to match the stylesheet.
        "chart_colors"      => ["#6d5019", "#7f5f1d", "#916f22", "#a37f28", "#b8912f", "#c7a450", "#d6b876", "#e4cb9c", "#f0dcb8"],
        "named_colors"      => ["danger" => "#d34f5c", "warning" => "#f5ca4a", "success" => "#42a759", "info" => "#886622", "primary" => "#1a1810", "secondary" => "#6a6058", "light" => "#f5f2ee", "dark" => "#38342a"],
        "amcharts_license_key" => "",      // commercial amCharts 4 license key

        // No "skin_colors" block: blk-style-n.css declares its own :root and would
        // override these anyway. Edit the stylesheet, not this.

        // FontAwesome icons
        "op_return_symbol"      => "far fa-comment-dots",
        "dev_symbol"            => "fas fa-cog",
        "spow_symbol"           => "fas fa-sun",
        "mnops_symbol"          => "fas fa-server",
        "dip2_symbol"           => "fas fa-envelope-open-text",
        "coldstake_symbol"      => "far fa-snowflake",

        // Footer and menu
        "copyright_enabled" => true,
        "copyright_message" => 'Blackcoin Block Explorer.&nbsp;©&nbsp;!#CY#!', // !#CY#! becomes the year range
        "show_socials"      => true,
        "social_buttons"    => [
            ["icon" => "fas fa-globe",  "title" => "blackcoin.org", "href" => "https://blackcoin.org/"],
            ["icon" => "fab fa-github", "title" => "GitHub",        "href" => "https://github.com/CoinBlack/blackcoin-more"],
        ],
        "custom_links"      => [            // ["icon" => "fas fa-link", "text" => "...", "href" => "https://..."]
        ],
        "show_menu_reflinks" => false,      // sponsor badges in the menu
        "hosting_ref"       => [],
        "wallet_ref"        => [],
        "operator_name"     => "",          // side menu badge and meta author
        "operator_url"      => "",
        "operator_logo"     => "",          // path under public/, e.g. "img/local/operator.svg"
        "operator_label"    => "Operated by",

    // Pages and features
        "overview_precision"    => 2,       // decimal places on overview pages
        "default_precision"     => 8,       // decimal places on detail pages
        "gui_refresh_sec"       => 10,      // auto-refresh of live pages
        "movements_overview_days" => 7,     // days of movements on the overview
        "show_pages" => [
            "about"         => true,
            "addresses"     => true,
            "burned"        => true,
            "markets"       => false,       // turn on with load_markets below
            "mining"        => false,       // PoW ended at block 10000 of 6.1M. With this off the
                                            // overview hashrate tile links to staking/ instead of
                                            // mining/, and the Blocks list drops its Pool column,
                                            // which on a PoS chain is a full page of dashes.
            "stats"         => true,
            "masternodes"   => false,       // Blackcoin has none
            "staking"       => true,        // this is the interesting one for a PoS chain
            "assets"        => false,
            "airdrop"       => false,
            "goldrush"      => false,       // needs shadow_accounting, see above
        ],
        "show_op_return"        => true,    // show OP_RETURN payloads
        "show_zerocoin"         => false,
        "show_shield"           => false,
        "show_burned"           => true,    // overview card
        "show_illegal_supply"   => true,    // overview card
        "export_csv_enabled"    => true,    // CSV buttons on address and group pages
        "export_csv_max_rows"   => 100000,  // most rows one CSV export will write; it streams, so this bounds the wait, not memory.
        "rvn_assets"            => false,   // Blackcoin has no asset layer

    // Markets -- off until you have verified the pairs you want to poll. Adding an
    // exchange that has delisted BLK leaves the markets page quietly empty.
        "load_markets"          => false,
        "markets_overview_days" => 14,      // chart window
        "vwap_enabled"          => true,
        "vwap_color"            => "#886622",
        "markets" => [                      // ["exchange" => "xeggex", "base" => "BTC", "quote" => "BLK", "link" => "https://..."]
        ],
        "base_prices" => [                  // fiat conversion of the base
            ["exchange" => "coinbase-pro", "fiat" => "USD", "base" => "BTC"],
            ["exchange" => "coinbase-pro", "fiat" => "EUR", "base" => "BTC"],
        ],

    // Admin area
        "session_inactivity_sec"    => 86400,   // idle TTL of admin sessions (baked into the index)
        "session_max_age_sec"       => 259200,  // absolute lifetime of admin sessions
        "dashboard_refresh_sec"     => 10,
        "magic_key"                 => "",      // secret for ?mn= that reveals hidden pages; empty disables it

    // API
        "api_max_requests_per_burst_period" => 15,  // calls per IP per burst window; 0 disables limiting
        "api_burst_period_seconds"          => 5,   // burst window (baked into the index)
        "api_unlimited_ip_addresses"        => ["127.0.0.1", "::1"],
        "api_blacklisted_ip_addresses"      => [],
        // MUST be filled in before this goes public if a CDN or front proxy sits in
        // front of it. With an empty list every visitor looks like one edge IP, and the
        // rate limit, the allow/block lists, admin sessions and login throttling all
        // key on the wrong address. See docs/examples/front-proxy.vhost.conf.
        "trusted_proxies"                   => [],

    // Ads, analytics, consent (all off for a self-hosted explorer)
        "ads_enabled"       => false,
        "cmp_enabled"       => false,       // consent banner; required in production when ads are on
        "cmp_property_id"   => "",
        "cmp_script"        => "js/local/cmp.js",
        "google_tag_id"     => "",
        "cloudflare_beacon_token" => "",
        "trustpilot"        => [],
        "ads_priority"      => [],
        "ads_fallback_ms"   => 1000,
        "ads_config"        => [
            "adsense_client_id"     => "",
            "sevio_account_id"      => "",
            "sevio_inventory_id"    => "",
            "units"                 => [],
        ],

    // Hosted-service expiry; keep disabled on a self-hosted explorer
        "subscription_enabled"  => false,
        "subscription_endtime"  => "",
    ];
