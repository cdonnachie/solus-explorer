# Configuration reference (`settings.php`)

`settings.php` is a PHP file at the repository root that fills the global `$settings`
array. It is not tracked by git; create it from one of the annotated templates in
`settings/`:

| Template | Use for |
|---|---|
| `settings.php.example` | plain proof-of-work chain (Bitcoin-like) |
| `settings.php.example-pos` | proof-of-stake chain with masternodes (PIVX/Dash family) |
| `settings.php.example-assets` | asset-enabled chain (Ravencoin family) |

Keys marked **required** have no fallback in the code.

Edits take effect on the next page request and the next loader run. Three groups of
settings are baked into MongoDB indexes when a collection is first created and need
the collection to be recreated to change: `session_inactivity_sec`,
`api_burst_period_seconds`, `log_record_timeout_sec`.

Older settings files may still contain `genesis_tx`, `rpc_timeout`,
`gethashps_method`, `max_coin_supply`, `fiat_price` or `show_bittube`. The code does
not read them; they can be deleted. RPC calls use fixed 5 s connect and 30 s request
timeouts, and the hashrate always comes from `getnetworkhashps`.

## Database

| Key | Default | Meaning |
|---|---|---|
| `db_type` | `mongodb` | Must be `mongodb`, the only supported backend. Any other value stops the explorer and the loaders at startup with an error message. |
| `db_protocol` | `mongodb` | URI scheme for the Mongo driver. |
| `db_host`, `db_port` | `127.0.0.1`, `27017` | Database server. |
| `db_user`, `db_pass`, `db_name` | **required** | User with `readWrite` on `db_name`. |
| `db_opts` | none | Extra driver options array, for example `["replicaSet" => "rs0"]`. |

## Daemon RPC

| Key | Default | Meaning |
|---|---|---|
| `rpc_protocol`, `rpc_host`, `rpc_port` | `http`, `127.0.0.1`, **required** | Daemon RPC endpoint. |
| `rpc_user`, `rpc_pass` | **required** | Must match `rpcuser`/`rpcpassword` of the daemon. |
| `getinfo_method` | | `getinfo` (old daemons) or `getnetworkinfo` (Bitcoin Core 0.16+). Ravencoin-family daemons, Avian and Evrmore among them, **removed `getinfo`** and answer `-32601 Method not found`, so they need `getnetworkinfo`. Any other value leaves version, protocol and connection count as "unknown". |
| `getchainsync_method` | | `getblockchaininfo` (synced when headers minus blocks is below `maturity`) or `mnsync` (Dash family). Other values mean "always synced". |
| `gethashps_multiplier` | 1.0 | Multiplies the reported hashrate (for daemons that report in a different unit). |
| `show_private_peers` | false | Whether peers on private address ranges appear on `/network/`. Left false, a peer on 10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, 100.64/10 (carrier NAT and Tailscale), `fc00::/7`, `fe80::/10` or `::1` is dropped from the peer tables, the client and protocol charts, the connection counts and the addnode list, including `/api/getconnectioncount/` and `/api/getaddnodelist/`. Those peers are the operator's own machines, and `/network/` is public. `.onion`, `.i2p` and `.cjdns` peers are not IP literals and are always shown. Set it true only where the whole network is private, such as a regtest or lab chain, which would otherwise leave the page empty. |

## Peer map

The network page can show where the chain's peers are: a world map shaded by
peer count, and a doughnut of countries beside it. Off by default, because it
costs two collections and a monthly cron entry.

| Key | Default | Meaning |
|---|---|---|
| `peer_geolocation` | false | Turns the whole feature on. Left false, `PEERS` and `GEOIP` are never created, the loader never calls into it, and the card does not render. |
| `peer_window_hours` | 24 | How far back the card counts, clamped to 1..168. The card's heading says which window it used. |
| `peer_retention_days` | 7 | How long a peer row outlives its last sighting before the loader prunes it. Never less than the window. |
| `geoip_sources` | the CC0 database below | Array keyed 4 and 6 with a CSV URL each. Only override to use a different database. |

Two pieces of data, both filled by scripts rather than by a page:

- **`GEOIP`** holds address ranges against country codes. `script/loaderGeoIp.php
  --yes` fills it from
  [`@ip-location-db/geo-whois-asn-country`](https://github.com/sapics/ip-location-db),
  which is built from registry whois and published geofeeds and released under
  CC0-1.0, so it carries no attribution condition on a public page. Any database
  in the same shape will do: CSV, no header, `start,end,CC` per row, one file per
  address family.
- **`PEERS`** holds one row per address the block loader has seen, with the
  country resolved when the address was first placed. The country is cached on
  the row so that rendering the card costs a single aggregate and no geo lookups
  at all.

The outbound and inbound peer tables further down the same page carry the
country code beside each address, read from the same cached rows rather than
looked up again, so the whole page costs one extra query. It is a tag against
the address and not a column of its own: the country is a property of the
address, not of the node answering on it, and a heading would promote a guess
to a field.

Both collections are created by the geo loader's first run, so turning the map on
is a settings key and one command. `script/create.php` also creates them, but that
script provisions a whole host and wants root to do it, which is more than adding
two collections to a chain that is already serving.

A run of the geo loader writes a whole new build beside the live one and only
then moves a marker document, so a download that fails halfway changes nothing
and the previous build keeps answering. Addresses move between countries slowly;
monthly is plenty.

Peers are recorded by `script/loaderMongo-blocks.php`, not by the network page.
A page that recorded peers would be sampling the explorer's visitors rather than
the chain's day, and would make a public request pay for an RPC call and a write.

The lookup is one indexed read. Ranges are stored as fixed-width hex strings cut
by `inet_pton`, which sorts them in address order, so finding the range an
address falls in is "the greatest start at or below it", then one comparison
against that range's end. That shortcut assumes a range starting earlier cannot
be the answer, which is not true of a database holding nested ranges, and the
published database holds about 6,600 of them. It is sound here because those
children are packed against their parent rather than scattered through it. That
was measured, not assumed: 400,000 addresses drawn at random from real ranges,
every one answered by the single read and every answer equal to a full backward
scan's. Swap in a database built differently and that is the property to
re-check.

What the card does **not** mean: it is not where the chain's users are. It is
where this node's peers are, biased towards its own corner of the network, and
an address is placed by where it is registered -- so a peer behind a VPN, or one
of the many that live in a data centre, shows where the server is. The card says
so beneath the map. Peers on private ranges never reach it, because
`getPeersInfo()` has already dropped them unless `show_private_peers` is set, and
a Tor or I2P peer has no address to place and is counted as Unknown.

`public/img/world-map.svg` carries one element per country, keyed `pm-` plus the
ISO 3166-1 alpha-2 code. A country too small to see at the rendered width gets a
marker instead of its outline -- Singapore and Hong Kong hold a real share of
most chains' nodes and are each a fraction of a pixel across, so without that
the map would quietly drop the countries it most needs to show. Colours are
written onto the elements as `fill` attributes from the chain's own
`chart_colors`, so the map matches the doughnut beside it, needs nothing from a
skin, and is not subject to the Content-Security-Policy.

## Chain definition

| Key | Meaning |
|---|---|
| `genesis_block` | Hash of block 0. Used as the sync anchor. **required** |
| `base58` | `["nw_bytes" => "00", "prefix" => "1", "alphabet" => "..."]` for P2PKH address rendering. |
| `segwit` | `["supported" => bool, "bech32_prefix" => "bc", "bech32_separator" => 1]`. |
| `coin_symbol` | Ticker. Lower-cased, also the OS user and daemon folder name used by `script/create.php`. |
| `coin_name` | Human-readable name; falls back to the upper-case symbol. |
| `maturity` | Coinbase maturity in blocks. Also the "synced" threshold and the suggested `maxreorg`. |
| `z_supply_mark`, `z_txid` | Zerocoin: property name of the zerocoin supply in `getblock`/`getinfo`, and the vin txid that marks a zerocoin spend. |
| `burn_addresses` | Addresses and script types (`nulldata`, `Fee Collector`) whose balance counts as burned. |
| `pow_algos` | Multi-algo chains only; absent by default. Shows which algorithm mined each block. See below. |
| `difficulty_bands` | Chains that step difficulty between regimes rather than retargeting smoothly; absent by default. Groups recent blocks by the difficulty they were found at. See below. |
| `block_version_mask` | Chains whose miners roll the block version (BIP320 / AsicBoost); absent by default. Bits to strip before a block is counted in the version histogram. See below. |

### Proof-of-work algorithms (`pow_algos`)

Optional, and absent from all three templates. Without it no algorithm is shown
anywhere, which is what a single-algorithm chain wants. With it, the blocks list gains
a badge beside each block hash, the block page gains an **Algorithm** row, and the
mining page gains an **Algorithm Split (24H)** card. The split is counted inside the
mining cache's existing pass over the last 24 hours of blocks, so it costs no extra
query; a configured algorithm that found no blocks in the window keeps its row at zero
rather than disappearing, because an algorithm that has stalled is worth seeing.

It also changes what the hashrate and difficulty figures mean, and is the only thing
that does. See **Hashrate and difficulty per algorithm** below.

```php
"pow_algos" => [
    "version_bit" => 16,
    "eras" => [
        ["from_time" => 0,          "algos" => ["X16R"]],
        ["from_time" => 1638847406, "algos" => ["X16RT", "MinotaurX"]],
    ],
],
```

An era begins at `from_time`, a block timestamp; a block belongs to the latest era it
is at or past. Within an era, `version_bit` of the block version selects `algos[1]`
when set and `algos[0]` when clear. An era naming a single algorithm ignores the bit.
Order does not matter — the eras are scanned, not assumed sorted.

Each algorithm gets a badge colour so two of them are told apart at a glance rather
than read word by word. Colours are assigned in the order the algorithms are listed,
from a cycle of `badge-info`, `badge-dark`, `badge-secondary`, `badge-default`,
`badge-primary`. That cycle deliberately skips `badge-success`, `badge-warning` and
`badge-danger`, because the blocks list already spends those three on the confirmations
badge in the next column. Override per algorithm with an optional `badges` map:

```php
"badges" => ["X16RT" => "badge-info", "MinotaurX" => "badge-warning"],
```

Any of the nine Bootstrap badge variants is accepted; anything else is ignored rather
than emitted, since an unstyled word on the page reads as a rendering fault. Every
variant is defined by the skin from its own tokens, so a custom skin carries through.

**Why time and not height.** These forks activate on a timestamp in consensus, not a
height. The example above is Avian, whose `UPGRADE_X16RT_SWITCH` and `UPGRADE_DUAL_ALGO`
are both `nTimestamp` values one second apart, which is why they collapse into one era
boundary rather than two. Keying on height would mean hard-coding a number that is only
correct for one chain and only approximately.

**Why not the daemon's `powtype`.** Avian's `getblock` returns a `powtype` field, but it
is derived from the same version bit, so it cannot see the single-algorithm era before
the fork — it reports the first ~274,000 blocks as `x16rt` when they were mined with
X16R. Reading the era from configuration is both more accurate and free: `block_version`
and `block_time_sec` are already stored on every block, so nothing is re-indexed and no
RPC call is made.

If a block's version is missing and its era names more than one algorithm, nothing is
shown for that block rather than a guess.

#### Hashrate and difficulty per algorithm

`getnetworkhashps` and `getdifficulty` each answer for **one** algorithm — whichever
the daemon's `-powalgo` names, which on Avian defaults to `x16rt`. On a chain mining
with two, both figures were therefore half the network reported as the whole of it,
with nothing on the page saying which half. On Avian the two algorithms split blocks
roughly evenly, so the hashrate tile was reporting one of two comparable halves.

With more than one algorithm configured for right now, the explorer asks the daemon
`getmininginfo` instead, which answers with every algorithm at once:

```
networkhashps, difficulty                 the -powalgo default
networkhashps_<algo>, difficulty_<algo>   one pair per algorithm
```

The suffix is the daemon's own lowercase name for the algorithm, which is
`strtolower()` of the name listed in `algos` above — Avian's internal names are
`x16rt` and `minotaurx` against configured `X16RT` and `MinotaurX`. So the keys are
derived from the names already configured and there is nothing new to set. **Spell
the names in `algos` the way the daemon spells them**, case aside; a name that does
not match a key is the same as the daemon not reporting it.

The hashrate and difficulty tiles on the overview and mining pages then show a row per
algorithm, badged in the same colours as the blocks list and the split card, instead of
one unlabelled number. `/api/getnetworkhashps/` and `/api/getdifficulty/` gain an
`algorithm` and an `algorithms` key, documented in [api.md](api.md).

The unlabelled headline figure beside them is still `getnetworkhashps` and
`getdifficulty`, exactly what it has always been, so a multi-algorithm chain spends
`getmininginfo` *on top of* its usual two calls rather than instead of them. Reading the
headline out of `getmininginfo` would save that round trip, and an earlier version did,
but its `networkhashps` is not dependably the same number — see **Which algorithm the
plain figures belong to** below. A headline that changes estimator on an upgrade is a
worse bargain than a round trip.

Nothing changes for a single-algorithm chain, and nothing changes when the daemon does
not report the per-algorithm keys — a plain Bitcoin-derived daemon, or a dual-algorithm
one before its fork activates. If any one expected key is missing the whole split is
dropped rather than published with a side missing, because a split that quietly drops
a side still reads as a complete picture, and that is a worse lie than the single
figure it would have replaced.

One caveat worth knowing: the hashrates of two algorithms **do not sum** — they measure
different work — so no total is shown anywhere, and the two numbers are not comparable
to each other.

#### Which algorithm the plain figures belong to

The explorer works out which algorithm the daemon's unlabelled figures belong to by
comparing the headline **difficulty** against each `difficulty_<algo>`. That value is a
direct read of the chainstate for one algorithm, with no window and no smoothing, so it
equals its own per-algorithm key exactly on every build that reports both.

It deliberately does not compare hashrates, though they look like they would do the same
job. `networkhashps` is an estimate over a short window, and how that window is walked
varies between daemon builds: Avian 0.5.0.6 reports a headline around 11% below
`networkhashps_x16rt` on a node whose `-powalgo` **is** `x16rt`, because its walk is not
filtered by algorithm and so divides one algorithm's work by a span containing the
other's blocks. A figure that is only equal on the build you happened to read the source
of cannot identify anything, and matching on it named no algorithm at all.

If two algorithms report the identical difficulty, or the daemon cannot be reached,
nothing is named — and nothing then inherits the history described below.

#### The seven-day chart

The **Hashrate & Difficulty (Last 7 Days)** card on the mining page becomes one card per
algorithm, each with its own axes. They are not one chart on purpose: Avian's MinotaurX
runs around 12 kH/s against X16RT's 250 MH/s, so on a shared linear axis MinotaurX would
lie flat along the bottom and say nothing. Each chart takes its SI prefix from the tile
above it, so a chart and its tile cannot disagree about megahashes and kilohashes.

The series come from new `CHAINMETRICS` fields the metrics loader writes on a
multi-algorithm chain, beside the ones it always wrote:

```
metrics.hashrate, metrics.difficulty            the -powalgo algorithm, as before
metrics.hashrate_<algo>, metrics.difficulty_<algo>
metrics.default_algo                            which algorithm the plain fields hold
```

`<algo>` is the lowercased algorithm name with anything that is not a letter, a digit or
an underscore replaced, since to MongoDB a dot in a field name is a path rather than a
name. Sampling adds one `getmininginfo` call to the two the loader already made; the
plain fields keep coming from `getnetworkhashps` and `getdifficulty` so that a row
written today stays comparable with every row above it.

**The default algorithm's history is complete from the start.** Its series falls back to
the plain `metrics.hashrate` and `metrics.difficulty` fields for every hour recorded
before the per-algorithm fields existed — not as a convenience, but because those
readings *are* that algorithm's and always were, which is the fault being fixed. The
other algorithms have no history to inherit and their lines begin where sampling begins;
on a seven-day rolling chart that resolves itself within a week.

If the default cannot be named — the daemon is unreachable, or two algorithms report the
identical difficulty — nothing inherits, and every line begins where sampling began.
Crediting a guess with a week of history would put one algorithm's work on another's
chart.

The stats page's long-run Proof-of-Work charts are a different series again
(`CHAINSTATS`, daily, with its own backfill in `script/backfillDifficulty.php`) and are
**not** split per algorithm.

### Difficulty bands (`difficulty_bands`)

Optional, and absent from all three templates. Without it nothing is shown, which is
what a chain that retargets smoothly wants. With it, the mining page gains a card
counting the last 24 hours and the last 7 days of blocks by the difficulty each was
found at.

Some chains step difficulty between regimes instead of moving it gradually: a floor
low enough that a CPU finds a block immediately, a reset ladder that climbs back by
fixed multiples, and the ordinary retargeted range. Which regime produced a block is
recorded in the block itself, so the card needs no new field and no reindex.

```php
"difficulty_bands" => [
    "title"  => "Block Mix",
    "note"   => "A reset mines about 8,000 blocks in a day, so the 7-day column "
              . "swings on whether a reset fell inside the window.",
    "bands"  => [
        ["name" => "Cheetah", "to"       => "0.01"],
        ["name" => "Reset",   "power_of" => 4],
        ["name" => "Spike",   "from"     => "1000000000"],
        ["name" => "Normal",  "from"     => "0.01"],
    ],
    "badges" => ["Cheetah" => "badge-success", "Reset"  => "badge-info",
                 "Spike"   => "badge-danger",  "Normal" => "badge-secondary"],
],
```

A band may be bounded by `from` (inclusive), `to` (exclusive), `power_of`, or any
combination of them, in which case all must hold. It may not be bounded by none of
them: a band that matches every block swallows every band listed after it, so one
with no bounds at all is dropped rather than rendered. The first listed band
containing a value wins, so list the specific before the general: a band left open at
one end must come after every band it would otherwise swallow. In the example `Normal`
is open above `0.01` and so goes last, and `Reset` comes before `Spike` because the
ladder's rungs from 4^15 upward are themselves above a billion. Rows appear in the
order given, and a configured band that found nothing today keeps its row at zero,
because on a chain whose ladder fires every few days an empty band is the interesting
fact. A difficulty matching no band is counted by none, so bands that do not add up to
the block count mean a hole in the configuration.

**`power_of` names a ladder.** `"power_of" => 4` matches difficulties of the form
4^k — 1, 4, 16, 64 and so on — which is what an anti-ASIC reset walks up as it climbs
back toward the real difficulty. A retarget essentially never lands on an exact power
of four, so the test separates reset blocks from ordinary ones exactly, and leaves no
number in the configuration tied to current network conditions.

That matters more than it first appears. The obvious alternative is a range, with the
boundary put somewhere between the ladder's top rung and the retargeted floor — but
on Cheetahcoin in December 2026 those were 4,194,304 and 5,360,565, about 1.28×
apart. A fifth off the hashrate and ordinary blocks start counting as resets. The
ladder test has no such boundary, and it does not need maintaining when a reset runs
to a higher rung than the last one did.

The rungs are generated rather than listed, up to the first one whose decimal string
no longer survives a round trip through a float — which is where the loader and the
explorer would begin to disagree, because the daemon's difficulty arrives as a JSON
number and so passed through a float on its way into the database. For base 4 that
falls at 4^24, so the list runs to 7.04 × 10^13: some sixteen million times the top
of Cheetahcoin's ladder, and past any difficulty a chain of this kind reaches. Below
the cap every rung is a power of two and exact in both representations.

**Bands, not exact values, everywhere else.** Outside a ladder the stored difficulty
has been rounded to `processing_precision`, and these constants are small: a floor of
`0.0019999` is stored as `0.00` on a two-decimal chain. `"to" => "0.01"` holds either
way, and also survives the chain changing the constant between releases —
Cheetahcoin's floor was `0.0025` in an earlier build and is `0.0019999` today. An
exact match would empty the column on either change, silently. Ladder rungs are
integers, so rounding cannot touch them and `power_of` is safe to match exactly --
but only because both windows compare numerically. The database matches the rung
list with `$in` on `Decimal128`, and the explorer renders both the block's
difficulty and each rung at `processing_precision` before comparing the strings.
Neither compares decimal objects directly: php-decimal's `==` compares precision
as well as value, and its string form keeps trailing zeros, so a stored
`4194304.00000000` and a rung `4194304` are one number that fails both tests.

A floor band holds only for as long as the chain's floor has been where it is now:
Cheetahcoin's `< 0.01` is right back to block 3,548,577 and not before it. The card's
windows are the last day and the last week, so they never reach an earlier era, but a
band set is not a statement about the whole chain and should not be read as one.

**Why not the gap to the previous block.** These mechanisms are described in terms of
time — "resets if no block is found for four minutes", "a block within 80 seconds may
be a spike" — and that is the wrong thing to count. A block timestamp is only loosely
ordered: consensus accepts one some way ahead of the node's clock and otherwise asks
only that it beat the median of the last eleven, so during exactly the bursts worth
measuring, neighbouring timestamps run backwards.

More fundamentally, a gap describes the job a miner was offered; the difficulty
describes the job that was done. Cheetahcoin block 5,327,717 was found at 20 billion,
about 2,400 times normal, **25 seconds** after its parent — so by gap it looks like
one of the fastest blocks on the chain, and by difficulty it is the hardest. Only the
second reading is true. This also means a Spike column counted here will be far
smaller than one counted by timing elsewhere: timing counts how often a spike job was
offered, difficulty counts how often somebody actually beat one. On Cheetahcoin that
was once in 44,754 blocks over 18 days — rare, but real, and worth its own row rather
than being folded into Normal.

**Badge colours** follow the same rule as `pow_algos`: assigned in listed order from a
cycle of `badge-info`, `badge-dark`, `badge-secondary`, `badge-default`,
`badge-primary`, which skips `badge-success`, `badge-warning` and `badge-danger`
because the blocks list spends those on the confirmations badge. The `badges` map
overrides them, and any of the nine Bootstrap variants is accepted. Reach for amber
and red only for bands that really are worth alarm: colouring the ordinary case
`badge-warning` makes a healthy chain look like a problem every time the page loads.

**Cost.** The 24-hour column is tallied inside the mining cache's existing pass over
the last day's blocks, so it costs no extra query. The 7-day column is counted in the
database with one aggregation over an indexed field, returning one row per band — on
a chain that mines 8,000 blocks in a day, fetching the week to count it in PHP would
move tens of thousands of block documents every two minutes.

`title` and `note` are operator text and render escaped. Both are optional; without
`title` the card reads **Difficulty Split**, and without `note` it has no footnote.

### Block version mask (`block_version_mask`)

Miners on SHA-256 chains commonly use **version rolling** (BIP320, the mechanism
behind AsicBoost): they treat bits 13-28 of the block version as extra nonce space
and change them freely while hashing. The version written into the block is then
close to random, so a chain that looks like it has two or three block versions
really records thousands of distinct values -- in the worst case a different one
on almost every block.

That breaks the Block Versions chart on the stats page in two ways. The chart gains
one series per distinct version, which is unreadable; and `CHAINSTATS` stores one
key per version per day, so the stats page has to hold a value for every
(day, version) pair at once. On a busy chain that is millions of entries and the
page exhausts PHP's memory limit before it renders.

Set the bits to strip:

```php
"block_version_mask" => 0x1FFFE000,     // BIP320: bits 13-28
```

Each version is reduced to `version & ~block_version_mask` before it is counted.
Versions that differ only in the rolled bits collapse into one, and their block
counts are added together, so the totals are unchanged. Bits 0-12 survive, which
is where BIP9 soft-fork signalling that matters in practice lives, and so do bits
29-31, which carry the version's top-level form.

Absent or `0`, nothing is masked and versions are recorded exactly as the daemon
reports them. Leave it out on any chain whose miners do not roll the version --
GPU-mined chains (KawPow and similar) and pure proof-of-stake chains do not.

The mask applies in three places: when the loader counts a block into `BLOCKSTATS`,
when `CHAINSTATS` daily buckets are built, and when the stats page reads either of
them. The last of these matters when you add the setting to a chain that is already
synced: rows written before the mask was configured still hold one key per rolled
version, and masking on read keeps the page working until those rows are rebuilt.

**Changing this setting on a synced chain does not rewrite history.** Existing
`BLOCKSTATS` and `CHAINSTATS` rows keep the keys they were written with. To get the
stored data down to the real versions, delete the `CHAINSTATS` collection and let
`script/loaderMongo-metrics.php` rebuild it -- it walks day by day from genesis and
can run in stages. `BLOCKSTATS` is only rebuilt by re-syncing, but it is read one
day at a time, so leaving it as it is costs storage rather than correctness.

### Backfilling difficulty history (`script/backfillDifficulty.php`)

`avgDifficulty` and `avgHashrate` on the stats page come from `CHAINMETRICS`, which
the metrics loader samples from the daemon every few minutes. That series begins the
day the explorer was stood up, so a chain added years after its genesis draws two
Proof-of-Work charts that are empty except for the last few days -- with correctly
scaled axes, which makes it look broken rather than absent.

Difficulty is recorded in every block, so the history can be rebuilt exactly:

```
php script/backfillDifficulty.php                     # report only, writes nothing
php script/backfillDifficulty.php --yes               # fill missing avgDifficulty
php script/backfillDifficulty.php --yes --hashrate    # also fill avgHashrate
php script/backfillDifficulty.php --yes --overwrite   # replace measured values too
```

Hashrate is not stored in a block, but it does not have to be guessed from a target
block time. `getnetworkhashps` is work divided by time and work per block is
`difficulty * 2^32`, so summing difficulty across a day and dividing by the day's
length reconstructs the same quantity the daemon reports. On a chain whose live
reading was 140.38 TH/s, a day of 842 blocks at difficulty 3,356,000 reconstructs
140.47 TH/s.

Days the metrics loader has already measured are left alone: a sampled reading is the
real one and this is a reconstruction. `--overwrite` replaces them, which is only
worth doing to make an older stretch consistent with a newer one. The current day is
never written, because its work total divided by a full 86400 reads low until
midnight.

A day that has blocks but no `CHAINSTATS` row is reported and skipped rather than
upserted, since the row would hold a difficulty and nothing else. Build the rows
first by letting the metrics loader run, then backfill.

### Block reward schemes (`block_schemes`)

Each block is classified PoW or PoS from its reward transaction. The scheme name
selects how the coinbase/coinstake outputs are split between miner or staker,
masternode and developer fee. Names understood by the loader:

`PoW`, `PoW+DEV`, `PoW+MN`, `PoW+MN+DEV`, `PoW+MLC`, `PoS`, `PoS+DEV`, `PoS+MN`,
`PoS+MN+DEV`, `PoS+MN+MLC`, `SPoW`.

| Option | Values | Meaning |
|---|---|---|
| `MN_vout` | `first`, `last` | Position of the masternode payment. `middle` is not implemented. |
| `DEV_vout` | `first`, `second`, `last`, or anything else | Position of the dev fee. Any other value makes the loader search `DEV_wallets` instead. |
| `DEV_wallets` | array of addresses | Dev-fee recipients. An output is counted as dev fee only if its address is listed here. |
| `PoS_vout` | `first`, `last` | `PoS+MN+DEV` only: whether the staker's outputs come before or after the masternode output. |
| `SPOW_wallets` | array | `SPoW` only. |

Example for a PIVX-like chain:

```php
"block_schemes" => [
    "PoW" => [],
    "PoS+MN" => ["MN_vout" => "last"],
    "PoS+MN+DEV" => ["PoS_vout" => "first", "DEV_vout" => "last",
                     "DEV_wallets" => ["D7...", "D8..."]],
],
```

## Loader behaviour

| Key | Default | Meaning |
|---|---|---|
| `timezone` | `UTC` | PHP timezone for all date handling. |
| `supply_chart_source` | `coincirculation` | `coincirculation` (computed by the explorer) or `coinsupply` (reported by the daemon) for the supply chart. |
| `loader_random_delay` | true | Sleep 0 to 10 s before each loader run (de-synchronises several coins on one host). |
| `processing_precision` | 8 | Decimal places of amounts written to the database. |
| `arbitrary_precision` | 21 | Significant digits of the `Decimal` type. |
| `market_precision` | none | Decimal places of VWAP. Set it when `load_markets` is on; a missing key logs a PHP warning. |
| `storage_improvement` | true | Do not store movements inside block documents and delete spent outputs from `VOUTS` (kept in rollback records). Leave on. |
| `rollback_depth` | 50001 | Blocks of rollback data to keep. 0 disables rollback data, which makes reorgs unrecoverable. |
| `loader_timeout_sec` | 120 | A pid file older than this is treated as stale and the owning process is killed with `kill -9`. The block loader refreshes its pid file; the metrics loader does not, so keep this above the longest metrics run. |
| `pidfile_update_interval` | 5 | Seconds between pid-file refreshes while loading. |
| `log_record_timeout_sec` | 1209600 | TTL of `LOADERLOG` records (baked into the index). |
| `stop_on_missing_vins` | false | Abort the loader on an unresolved input instead of logging it. Debug aid. |
| `debug_enabled` | false | Verbose per-tx output in the loader and ad-slot logging in the browser console. |
| `calculate_chain_stats` | true | Build daily `CHAINSTATS` buckets (stats page). |
| `count_cache_ttl_sec` | `600` | How long a row count for a paged list is reused, in seconds. An address with millions of movements costs seconds to count and the figure only fills in a "of N entries" label, so it is memoised in `CACHE`. Only counts that were slow or large are stored, so a crawler asking after unknown addresses cannot grow it. `0` counts on every request. |
| `address_chart_time_limit_ms` | `8000` | Ceiling, in milliseconds, on the server-side query behind the address movement chart. The chart sums gross received and sent per day. Since 2.0.287 `address_asc_time_desc_amounts` carries both, so the aggregation reads index keys only and costs about 0.006 ms per movement — but that is still proportional to the address's history, so a few million movements outruns any web timeout. `address_chart_max_moves` is what bounds the work; this is the backstop for when it has not. Deliberately shorter than the 20 s a count gets, because by the time the chart is fetched the page is already drawn. An address that exceeds it is told so rather than left loading. `0` removes the ceiling, and restores the behaviour where such a request runs until something upstream gives up. |
| `chart_retry_after_sec` | `600` | How long an address that exceeded `address_chart_time_limit_ms` is remembered as such, in seconds, so the next reader is answered immediately instead of paying the ceiling again. Stored as a few bytes per address in `CACHE`; only failures are recorded. `0` retries on every request. |
| `address_chart_max_moves` | `250000` | The most movements the address movement chart will aggregate. An address with more is charted from its `address_chart_max_moves`-th most recent movement, and the page says so above the chart. Bounding by count rather than by elapsed time is deliberate: an address can take millions of movements inside a fortnight, so "the last 180 days" would bound nothing. Finding the cut-off is one covered index walk of this many entries, about 10 ms at the default, and nothing at all for an address that has fewer. `0` charts the whole history whatever it costs, leaving `address_chart_time_limit_ms` as the only protection. |
| `genesis_airdrop_enabled` | false | Track genesis airdrop claims (Evrmore). Creates `AIRDROPS`. |
| `shadow_accounting`, `shadow_config` | false | Blackcoin "Gold Rush" shadow ledger. `shadow_config` keys read: `start_height`, `end_height`, `page_size`, `include_in_supply`. Enable before the initial sync, or use `script/shadowBackfill.php`. |

## Masternodes

| Key | Meaning |
|---|---|
| `list_masternodes_method` | `listmasternodes`, `masternode_list`, `masternodelist` (DIP2), `smartnode_list_json`, `masternode_list_full`, `masternode_list-details`. Any other string (the templates use a `!` prefix for this) disables the list. |
| `count_masternodes_method` | `masternode_count`, `getmasternodecount`, `smartnode_count`. Anything else falls back to `masternodecount`. |
| `list_masternodes_columnmap` | Column index map for `masternode_list_full`. |
| `masternode_collateral` | Collateral amount, or `-1` to use `variable_collateral`. |
| `variable_collateral` | `[start_height => amount, ...]` listed **highest height first**. |
| `masternode_caching_enabled` | Cache the masternode list in `MASTERNODES` (24 h TTL) from the metrics loader instead of calling the daemon on each page view. |
| `dip2_support` | Decode ProRegTx, ProUpServTx, AssetLock and similar special transactions. `show_dip2` toggles display only. |

## Pages and features

`show_pages` is an array of booleans: `about`, `addresses`, `assets`, `burned`,
`goldrush`, `markets`, `masternodes`, `mining`, `staking`, `stats`,
`airdrop`. Pages not listed (blocks, transactions, mempool, network,
movements, addresses) are always on. A hidden page can still be opened with
`?mn=<magic_key>`.

| Key | Default | Meaning |
|---|---|---|
| `rvn_assets` | false | Ravencoin-style assets: creates `ASSETS`, `ASSETMOVES`, enables asset pages and API. |
| `show_asset_messages` | false | Show IPFS messages attached to assets. |
| `ipfs_explorer_link` | none | Gateway URL with `!#IPFS-HASH#!` placeholder, for example `https://cloudflare-ipfs.com/ipfs/!#IPFS-HASH#!`. |
| `show_op_return` | true | Show OP_RETURN payloads. |
| `show_zerocoin` | false | Zerocoin columns. |
| `show_shield`, `show_burned`, `show_illegal_supply` | false, true, true | Overview cards. |
| `export_csv_enabled` | true | CSV download buttons on address, group and asset pages. |
| `export_csv_max_rows` | `100000` | Most rows one CSV export will write for a single address. The export streams from the database cursor, so this is not a memory limit — it bounds how long the reader waits and how long a cursor stays open. When an export stops at this number it says so in a final row, rather than handing over a short file that looks complete. `0` removes the cap, which on an address with millions of movements means a download nobody waits for. |
| `movements_overview_days` | 7 | Days of movements shown on the overview. |
| `site_notice` | none | A notice bar above the content on every public page, for something a visitor needs to know whatever page they land on. `["enabled" => bool, "level" => "danger"\|"warning"\|"info", "text" => string, "link_text" => string, "href" => string]`. Server-rendered with no dismiss button, so it does not come back on the next page view. `href` is dropped unless it is `http(s)`, and `level` falls back to `warning` if it is not one of the three. Absent or `enabled => false` emits nothing at all. The admin console does not show the bar. An optional `search_hint` adds the same warning, with the same link, inside the search not-found modal, which is where a visitor looking up something from the wrong chain lands; that one does show in the admin console, because it explains why a particular lookup failed. |
| `special_features` | none | Coin-specific hooks (`MDAO_API`, `MDAO_balance`). |

### The About page

The feature list on `/about/` is built from this deployment's own settings rather
than written out in the template, so it cannot advertise something the explorer
does not do. Each bullet is gated on the same key that gates the page or the
loader behaviour it describes:

| Bullet | Shown when |
|---|---|
| Asset tracking | `rvn_assets` |
| Mining history | `show_pages["mining"]` |
| Staking activity | `show_pages["staking"]` |
| Masternode tracking, DIP-2 | `show_pages["masternodes"]` or `dip2_support` |
| DASH Credit Pool (DIP-27) | `dip2_support` |
| Zerocoin, Shield, Cold Staking | `show_zerocoin` |
| Burned coin accounting | `show_pages["burned"]` |
| Market integration | `load_markets` or `show_pages["markets"]` |
| CSV export | `export_csv_enabled` |

Orphan rollback, address grouping, unbalanced-transaction detection and the JSON
API are always listed: every deployment has them.

Two more things on that page come from `settings.php` rather than the template,
because they are claims about *your* instance and not about the software: the
**Who runs this explorer** card (the `operator_*` keys, three of which the side
menu already uses) and the **Project status** line
(`about_status`). Leave `about_status` empty and the page states the licence and
nothing else. It deliberately carries no support end date: a date that belongs to
the upstream project reads to a visitor as "this explorer is closing".

## Markets

| Key | Default | Meaning |
|---|---|---|
| `load_markets` | true | Poll exchanges from the metrics loader. |
| `markets` | `[]` | List of `["exchange" => ..., "base" => "BTC", "quote" => "<SYM>", "link" => "<url>"]`. |
| `base_prices` | coinbase-pro BTC-USD and BTC-EUR | Fiat conversion of the base. Only `coinbase-pro` is implemented. |

**A coin with no BTC pair.** The fiat pipeline multiplies the circulating supply by the
VWAP, then multiplies that by `base_prices["USD"]`. List only stablecoin pairs and point
`base_prices` at the stablecoin instead, so the multiplier is about 1.00 and the USD
figure is right:

```php
"markets" => [
    ["exchange" => "nonkyc", "base" => "USDT", "quote" => "<SYM>", "link" => "..."],
],
"base_prices" => [
    ["exchange" => "coinbase-pro", "fiat" => "USD", "base" => "USDT"],
],
```

Everything that names the pairing currency then follows `markets`, via
`marketBaseSymbol()` in `lib/common.php`: the tile captions on the overview and markets
pages, the price chart's axis and series on the stats page, the per-address value
popover, the masternode collateral column, and the currency key in
`getmarketcapitalization`. Set the pair and the labels say `USDT`.

Before 2.0.323 every one of those said `BTC` literally, so a correct USDT price of 1.00
was announced as "BTC PRICE (USD)" — which reads as a catastrophic fault in the data
rather than a wrong caption. The same assumption had a quieter half: `max_price` and the
top-level `percent_change` in `getLatestMarketsData()` only updated for a metric whose
base was the string `BTC`, so on a stablecoin-only chain they stayed at zero. If you are
reading figures recorded before 2.0.323, those two are not to be trusted.

**NestEx names the sides the other way round.** Its `/cg/tickers` calls the coin the
`base_currency` and what the coin is priced in the `target_currency`, which is the
reverse of a `markets` entry, where `quote` is the coin. The adapter swaps them, so a
`markets` entry is written the same way as for every other exchange — `"base" =>
"USDT", "quote" => "<SYM>"`. Worth knowing only if you are reading the raw ticker
alongside the explorer and wondering why the volumes look transposed.

**Never list pairs in different currencies together.** VWAP sums `latest * quote_volume`
across every market with no check on what currency `latest` is in, so a USDT pair and a
DOGE pair average into one meaningless number. Pick one pairing currency.
| `markets_overview_days` | 14 | Chart window. |
| `vwap_enabled`, `vwap_color` | true | Volume-weighted average price line. |

Exchange identifiers accepted by the loader: `coinbase-pro`, `binance`, `bittrex`,
`bitfinex`, `bitforex`, `birake`, `coinex`, `coinsbit.io`, `crex24`, `deliondex`,
`dex-trade`, `escodex`, `exchangeassets`, `exmo`, `finexbox`, `graviex`, `hitbtc`,
`hotbit`, `huobi`, `kukoin`, `livecoin`, `mercatox`, `nestex`, `okex`, `poloniex`,
`probit`, `nonkyc`, `quan2um`, `quantadex`, `southxchange`, `stex`, `tradeogre`,
`tradesatoshi`, `vcc`, `whitebit`, `xeggex`, `xt.com`. Many of these venues no longer exist; a dead
market only produces an empty data point. `quantadex` and `escodex` use a websocket
to `bitshares.openledger.info`.

## Appearance and branding

| Key | Default | Meaning |
|---|---|---|
| `title` | | Page title and header. |
| `explorer_address` | | Absolute base URL without trailing slash (`https://host` or `https://host/<prefix>`). Empty string means "derive from the request", which only works for a plain virtual host. |
| `cookie_domain`, `cookie_path` | **required for /admin-console/** | Host and path prefix used for the admin session cookie and canonical URLs. `cookie_path` is `""` for a plain host and `/<sym>` behind a path prefix; the cookie path becomes `cookie_path . "/admin-console/"`. |
| `favicon_path` | `img/favicon.ico` | Relative to `public/`. |
| `logo_image` | `logo.svg` | File in `public/img/`. `logo_height`, `logo_width` are CSS sizes. |
| `theme_stylesheet` | `style-n.css` | File in `public/css/`. See [Creating a skin](#creating-a-skin). |
| `explorer_skin` | `solus-skin` | Body class. Keep `solus-skin`. |
| `nav_image` | `img/navback_hex_hd.jpg` | Side-menu background. |
| `skin_colors` | shipped skin values | The skin's colour tokens, emitted as `:root` custom properties before the stylesheets. Every token is optional; set only what you change, with no CSS edit. Full list in `ui_getSkinTokenDefaults()` (`lib/explorerUi.php`). See [Creating a skin](#creating-a-skin). Invalid values are ignored and fall back to the default. |
| `chart_colors`, `named_colors` | | Palettes used by charts. `chart_colors` is also published to CSS as `--chart-1` … `--chart-N`. `named_colors` is read by chart code only and does **not** set the skin — use `skin_colors` for that. |
| `pool_colors` | *(eight hues)* | The colours mining pools are shown in. Optional; see **Pool colours** below. |
| `amcharts_license_key` | `""` | Commercial amCharts 4 license key. Empty keeps the small amCharts logo on every chart, as the amCharts free license requires. Set it only if you hold a commercial amCharts 4 license; the footer then calls `am4core.addLicense()` before any chart is drawn. |
| `is_oem` | false | Remove the Solus Explorer name from meta keywords and use the neutral side-menu background. |
| `*_symbol` | FontAwesome classes | Icons for OP_RETURN, asset messages, dev fee, SPoW, masternode, DIP2, cold stake, airdrop, shield, MLC. |
| `meta_keywords`, `meta_description` | | HTML meta tags. |
| `copyright_message` | "Powered by Solus Explorer" | Footer HTML; `!#CY#!` becomes the year range. The misspelled key `copyright_mesage` found in old settings files is ignored. `copyright_enabled` toggles it. |
| `social_buttons`, `custom_links` | `[]` | Menu entries `["icon" => "fab fa-x", "title" => ..., "href" => ...]`. `show_socials` toggles the block. |
| `operator_name`, `operator_url`, `operator_logo`, `operator_label` | `""`, `""`, `""`, "Operated by" | Who runs this explorer. The side-menu footer shows `operator_label` above `operator_name`, linked to `operator_url`; it never shows the logo, because a 25px strip renders an avatar too small to read. `operator_logo` (path under `public/`) is for the About page, which shows it 56px beside the name. It is not cropped to a circle, so supply a rounded file if you want one. The name is also used for the `author` meta tag and the JSON-LD `provider` on the overview page. |
| `operator_description`, `operator_contacts` | `""`, `[]` | Shown in the **Who runs this explorer** card on the About page, alongside `operator_label`/`operator_name`/`operator_logo`. `operator_description` is one sentence of prose; `operator_contacts` is a list of rows, `["label" => "Discord", "text" => "name shown", "href" => "https://..."]`. `href` may be omitted for a row that is not a link, and `text` falls back to `href`. With all of these empty and no `operator_name`, the card is not rendered. |
| `about_status` | `""` | The **Project status** line on the About page. Empty shows only the licence: *"Solus Explorer is open-source software under the MIT License."* Write your own statement here if you want to tell visitors how long you intend to run the explorer. See [The About page](#the-about-page). |
| `hosting_ref`, `wallet_ref`, `show_menu_reflinks` | `[]`, `[]`, false | Sponsor badges in the menu, `["name" => ..., "img_src" => "/img/...", "href" => "https://...", "text" => "Hosted by"]`. `href` is used as is; `img_src` is relative to `explorer_address`. Optional `height` sizes the image and defaults to `18px`, which suits a square mark; a wider lockup with words in it wants more. The two refs share the menu row when both are set and one on its own takes the whole row, so a wide mark is not clamped to half the menu and clipped. With no `img_src` the badge renders `name` as text and `height` does nothing. Shown only when `show_menu_reflinks` is true. `show_donate` and `donate_wallets` in old settings files are not read. |
| `overview_precision`, `default_precision` | 2, 8 | Decimal places on overview and detail pages. |
| `gui_refresh_sec` | 10 | Auto-refresh of live pages. |

### Creating a skin

Skin colours live in `settings.php`, not in CSS. `public/css/style-n.css` paints with
`var(--token)` throughout, and the tokens are emitted into every page from
`skin_colors` before the stylesheets load. **Changing colours needs no CSS edit:**

1. Set the tokens you want in `settings.php`:
   ```php
   "skin_colors" => [
       "primary"     => "#3d799c",   // brand blue
       "btn-primary" => "#ff4a67",   // pink action buttons
       "navbar"      => "#3f5c80",
   ],
   ```
   Every token is optional and defaults to the shipped value, so set only what changes.
   The full list is `ui_getSkinTokenDefaults()` in `lib/explorerUi.php`.
2. Put the logo and favicon in `public/img/local/` and set
   `"logo_image" => "local/<file>"` and `"favicon_path" => "img/local/<file>"`.
   Optionally set `"nav_image" => "img/local/<file>"` for a side-menu background.
   Both `public/img/local/` and `public/css/local/` are git-ignored, so operator
   artwork cannot be committed by accident (CONTRIBUTING rule 6) and a stale copy of
   a shipped default cannot block a `git pull`. The paths are plain concatenations,
   so a sub-folder needs no code change.
3. Match `chart_colors` to the new palette so charts fit the skin. `chart_colors` is
   also published to CSS as `--chart-1` … `--chart-N`.
4. Optionally set `pool_colors`. It is a separate list from `chart_colors` for a
   reason — see below.

### Pool colours

A named mining pool is shown as a coloured badge on `/blocks/`, on each block page
and in both tables on `/mining/`, where its slice of the share chart takes the same
colour. Anything with no pool name — an unmatched tag, a block with no tag — is grey
in all of them, so the chart reads as how much of the window is attributed.

Leave `pool_colors` out and the explorer uses eight hues chosen to stay separable
under the two common forms of colour blindness, with white text that clears WCAG AA
on every one. To use your own:

```php
"pool_colors" => ["#2976d2", "#c1552b", "#15875e", "#9f6c00"],
```

Any CSS colour is accepted and an entry that is not one is dropped; an empty or
missing list falls back to the default. Badge text is picked per colour, black or
white, whichever the background carries better — so a light entry still reads.

**Write them as hex or `rgb()`.** That choice of text colour is measured from the
value, and a CSS keyword cannot be measured: a keyword naming a pale colour gets
white text and will not be readable.

**This is not `chart_colors`, and reusing that list is a mistake.** `chart_colors`
ships as one hue in nine shades, which is right for ordered shares in a doughnut and
useless for telling one pool from another.

**Colour is a recall aid, not an identity.** Eight distinct hues is about the limit
for colour-blind separability, and no set of eight survives the test that applies
when any two can sit side by side — which a table column is. A pool's name is
therefore always on the badge and in the chart legend, and nothing in the explorer
asks a reader to tell two pools apart by colour alone. Keep that true in a custom
list: more entries will not make colour safe to read on its own.

A pool is given the lowest free slot in the list when it is first named, keeps it
through a rename, and gives it up when deleted. Past the length of the list the
slots wrap, so a ninth pool repeats the first one's colour. The admin Labels page
can move a pool to any slot — see **Mining pools** in
[operations.md](operations.md).

**The list is positional.** A pool stores the index it holds, not the colour, so
replacing an entry recolours whichever pool is on that slot — which is the way to
change one pool's colour for every deployment at once. *Removing* an entry shifts
every slot after it and recolours several pools, so change entries in place.

> **Two different "primary" colours.** `primary` is the brand blue used by
> `.primary-color` and link hovers. `btn-primary` is the **pink** action-button accent,
> because the skin re-skins Bootstrap's `.btn-primary`. To put the brand blue on a
> control, use `.primary-color` or `var(--primary)` — not `.btn-primary`.

A handful of single-use shades (focus rings and a few badge variants) are still literal
values in `style-n.css`; they are listed nowhere because each is used once. Change them
in a copy of the stylesheet if you need to.

To restyle beyond colours, copy the stylesheet
(`cp public/css/style-n.css public/css/local/<sym>-style-n.css`), set
`"theme_stylesheet" => "local/<sym>-style-n.css"` and keep `explorer_skin` at
`solus-skin`. Copy it rather than editing `style-n.css` in place: that file is a
tracked default and still changes between releases.
A copied stylesheet may also declare its own `:root` to override the tokens from
`settings.php`, since it loads after them.

Skins and logos are configuration, like `settings.php`: keep them in your own
deployment rather than in this repository.

## Admin area

| Key | Default | Meaning |
|---|---|---|
| `session_inactivity_sec` | 86400 | Idle TTL of admin sessions (baked into the `USERSESSIONS` index, and checked on every request). |
| `session_max_age_sec` | 259200 | Absolute lifetime of an admin session, however active. |
| `dashboard_refresh_sec` | 10 | Admin dashboard refresh. |
| `magic_key` | | Secret for `?mn=` URL parameter that reveals hidden pages and sections. Empty disables it. |

## API

| Key | Default | Meaning |
|---|---|---|
| `api_max_requests_per_burst_period` | 15 | Successful calls per IP per burst window. 0 disables limiting. |
| `api_burst_period_seconds` | 5 | Burst window (TTL of `APIRATELIMITER`, baked into the index). |
| `api_unlimited_ip_addresses` | `["127.0.0.1", "::1"]` | IPs exempt from limits, for example the coin website. |
| `api_blacklisted_ip_addresses` | `[]` | IPs that get HTTP 551 on every call. |
| `trusted_proxies` | `[]` | Proxies (IPs or CIDR ranges) whose `X-Forwarded-For` is believed. Empty: the client address is `REMOTE_ADDR`. Behind a front proxy or CDN, list the proxy and the CDN ranges; the client is then the right-most `X-Forwarded-For` entry that is not a listed proxy. The address is used for API rate limits, the API allow and block lists, admin sessions, login throttling and usage statistics. `Client-IP` is never used. |

Behind a reverse proxy the client IP is taken from `X-Forwarded-For` as a raw string.
List the exact string that arrives at PHP.

## Ads, analytics, consent

| Key | Default | Meaning |
|---|---|---|
| `ads_enabled` | false | Master switch for the ad waterfall. Also bypasses the subscription check. |
| `ads_priority` | `["sevio","bitmedia","adsense"]` | Provider order. |
| `ads_config` | | `adsense_client_id`, `sevio_account_id`, `sevio_inventory_id`, and `units` keyed by slot (`ftr-l-728`, `ftr-r-728`, `ftr-l-320`, `ftr-m-320`, `ftr-r-320`), each with `sevio_id`, `bitmedia_id`, `adsense_id`. |
| `ads_fallback_ms` | 1000 | Time in ms a provider gets to fill a slot before the next one is tried. Either a number for all providers or a map such as `["sevio" => 3500, "bitmedia" => 900, "adsense" => 900, "default" => 900]`. Missing entries fall back to `default` (1000); Sevio gets 3500 unless set, because its Prebid wrapper runs an auction. |
| `cmp_enabled`, `cmp_property_id`, `cmp_script` | false, `""`, `js/local/cmp.js` | With ads on: show the InMobi Choice consent banner to visitors in consent scope. InMobi's tag is not part of this repository: save the universal tag JavaScript from the InMobi Choice portal as `public/<cmp_script>` (the default folder `public/js/local/` is git-ignored). The tag gets `data-property-id` from `cmp_property_id`. When `cmp_enabled` is false, the property id is empty or the file is missing, those visitors get a deny-all TCF stub (`js/consent-deny.js`), which is **not acceptable in production**. Visitors outside consent scope get no TCF API at all. |
| `consent_countries` | EU, EEA (IS, LI, NO), GB, CH | ISO 3166-1 alpha-2 codes of the countries in consent scope. The visitor's country is read from Cloudflare's `CF-IPCountry` header; a missing or unknown country (`XX`) counts as in scope, so without Cloudflare every visitor gets the banner or the stub. With ads on, the response header `X-Consent-Mode: <country>; cmp|deny-stub|none` shows the decision. |
| `google_tag_id` | `""` | Google Tag Manager container; injected on every page when non-empty, regardless of consent. |
| `cloudflare_beacon_token` | `""` | Cloudflare Web Analytics token; the beacon loads on every page except `/admin-console/` when set. |
| `cloudflare_zone_beacon` | `false` | Set when the **Cloudflare zone** injects its own Web Analytics beacon at the edge. Widens the CSP to allow it; the app still emits no beacon of its own. |
| `trustpilot` | `[]` | Trustpilot widget in the side menu: `["business_id" => ..., "template_id" => ..., "token" => ..., "review_url" => ...]`. Shown when `business_id` and `template_id` are set. Replaces `trustpilot_enabled`. |
| `subscription_enabled`, `subscription_endtime` | | Hosted-service expiry. After the end time the block loader stops; 7 days later the API answers 402. Keep `false` on a self-hosted explorer. |

Older per-coin files contain flat `provider`, `sevio_account_id`, `ads_units` and
`ads_providers` keys. The current code ignores them; migrate to `ads_priority` plus
`ads_config`.

## Layout files

Pages include one of two layout pairs. Everything both pairs share lives in
`layout_*.php` partials, so markup is edited in one place.

| File | Used by | Contains |
|---|---|---|
| `header.php` / `footer.php` | the 25 public pages | public CSP, ad slots, ad waterfall |
| `header-admin.php` / `footer-admin.php` | `/admin-console/` | the strict admin CSP, no third parties |
| `layout_head.php` | both | `<head>`: meta, title, canonical, Open Graph, skin tokens, stylesheets, jQuery |
| `layout_sidenav.php` | both | side menu: logo, search, page links, socials, banners, operator badges |
| `layout_toasts.php` | both | subscription-expiry notices |
| `layout_navbar.php` | both | content wrapper, top navbar, top search bar |
| `layout_footer_shared.php` | both | search-not-found modal, copyright |
| `layout_scripts.php` | both | Bootstrap, DataTables, amCharts, beacon, document close |
| `layout_adstack.php` | public only | ad/consent resolution and the public CSP, incl. `$ads_core` and `$sevio_partners` |
| `layout_ads_slots.php` | public only | the five footer ad containers |
| `layout_ads_waterfall.php` | public only | the per-slot provider waterfall |

The split is why the admin console cannot serve ads: it is not a flag, the admin pair
simply never loads the three ad files. Nothing in `public/includes/` is a page, and its
`.htaccess` denies direct requests.

## External hosts and CSP

The explorer sends its own `Content-Security-Policy`. The public pages build it in
`public/includes/layout_adstack.php`, included by `public/includes/header.php`; the admin
console builds its own in `public/includes/header-admin.php`. Browsers of visitors must be
able to reach these hosts;
if a corporate proxy, a CDN rule or a second CSP filters requests, allow them:

| Host | Loaded | What |
|---|---|---|
| `ajax.googleapis.com` | every page | jQuery 3.7.1 |
| `cdnjs.cloudflare.com` | every page | perfect-scrollbar 1.4.0 (side menu) |
| `cdn.amcharts.com` | overview, address, assets, stats, admin dashboard | amCharts 4.10.40 |
| `www.googletagmanager.com` | `google_tag_id` set | Google Tag Manager |
| `static.cloudflareinsights.com`, `cloudflareinsights.com` | `cloudflare_beacon_token` **or** `cloudflare_zone_beacon` set | Cloudflare Web Analytics. The zone can inject this beacon at the edge whatever `settings.php` says — it rewrites the HTML on the way out, for browser-like requests only, so it does not show up in `curl` or in local testing. If the browser console reports it blocked by CSP, set `cloudflare_zone_beacon`. |
| `widget.trustpilot.com` | `trustpilot` set | Trustpilot widget |
| ad, consent and font hosts listed in `$ads_core` and `$sevio_partners` (`layout_adstack.php`) | `ads_enabled` true, never on `/admin-console/` | Ad waterfall and InMobi Choice |

The three library CDNs are pinned to exact versions and carry Subresource Integrity
hashes, so a changed file is refused by the browser. To upgrade one, change the URL
and the `integrity` value in `public/includes/layout_head.php` (jQuery) or
`public/includes/layout_scripts.php` (perfect-scrollbar, amCharts). Both are shared by the
public and admin layouts. A page that draws amCharts charts sets `$use_amcharts = true;`
before including the footer.

The public pages allow `'unsafe-inline'` and `'unsafe-eval'` scripts, because the ad
and consent scripts need them. On an explorer without ads, the policy can be tightened
in `layout_adstack.php`. The admin area always gets a separate, strict policy: only the explorer
itself and the three library CDNs, no frames, `connect-src 'self'`, no `'unsafe-eval'`,
and it cannot be embedded in other pages. Its inline scripts are still allowed, because
the admin pages load HTML fragments that carry no nonce.
The Cloudflare Web Analytics script has no integrity hash, because Cloudflare
updates it in place.

## Known quirks

* `getinfo_method` must be `getinfo` or `getnetworkinfo`; any other value shows
  version, protocol and connections as "unknown". The same two fields read
  "unknown" while everything else works when the method is set to one the daemon
  does not implement: the RPC error is returned rather than thrown, so the daemon
  still reports ONLINE and the connection count, which comes from a separate call,
  is still correct. Ravencoin-family daemons need `getnetworkinfo`.
* `burn_addresses` is read through a misspelled `isset` check, so burned coins are
  always computed from the `Fee Collector` pseudo-address.
* Dropping a provider from the waterfall because its IDs are missing does not work;
  edit `ads_priority` explicitly.
* A `theme_stylesheet` that does not exist in `public/css` is not reported; the page
  renders unstyled.
