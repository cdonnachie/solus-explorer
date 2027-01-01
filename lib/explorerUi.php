<?php

use Decimal\Decimal;
use WebSocket\Exception;

  include_once __DIR__ . '/common.php';
  // shadow ledger (Gold Rush) helpers - inert unless "shadow_accounting" is enabled
  include_once __DIR__ . '/loaderShadow.php';
  // peer geography helpers - inert unless "peer_geolocation" is enabled
  include_once __DIR__ . '/peerGeo.php';

  /**
   * A quantum (post-quantum migration) address is a native witness v16 program, rendered as a
   * bech32m string under the coin's segwit prefix.
   *
   * @param string $address
   * @return bool
   */
  function ui_isQuantumAddress($address){
      global $settings;
      if (!is_string($address) || $address === "") { return false; }
      if (!isset($settings["segwit"]["bech32_prefix"])) { return false; }
      $prefix = $settings["segwit"]["bech32_prefix"];
      $sep    = isset($settings["segwit"]["bech32_separator"]) ? (string)$settings["segwit"]["bech32_separator"] : "1";
      $head   = $prefix.$sep;
      if (strpos($address, $head) !== 0) { return false; }
      // bech32 charset position of the witness version character; 's' == 16
      $vchar = substr($address, strlen($head), 1);
      return ($vchar === "s");
  }

  /**
   * Address labels (ADDRESSES.alias, ADDRESSGROUPS.tags) are operator input and may have
   * been written with mongosh, so every output path escapes them here.
   */
  function ui_labelBadge($text, string $class = 'badge-info ml-1 mb-1') : string {
      $text = (string)$text;
      if ($text === '') { return ''; }
      return "<span class='badge ".$class."'>".h($text)."</span>&nbsp;";
  }
  function ui_labelBadges($alias, $tags, string $alias_class = 'badge-info ml-1 mb-1', ?string $tag_class = null) : string {
      $out = ui_labelBadge($alias, $alias_class);
      foreach ((is_array($tags) || is_object($tags)) ? $tags : [] as $tag) {
          $out .= ui_labelBadge($tag, $tag_class ?? $alias_class);
      }
      return $out;
  }
  // CSV field: quoted, and a leading = + - @ tab or CR made inert so spreadsheets don't run it as a formula
  function ui_csvText($text) : string {
      $text = (string)$text;
      if ($text !== '' && strpos("=+-@\t\r", $text[0]) !== false) { $text = "'".$text; }
      return '"'.str_replace('"', '""', $text).'"';
  }
  // '' when a new alias or tag is acceptable, otherwise the message for the admin
  function ui_labelError(string $label) : string {
      if ($label === '') { return 'Enter a label.'; }
      if (!preg_match('//u', $label)) { return 'The label is not valid UTF-8 text.'; }
      if ($label !== trim($label)) { return 'Remove the spaces at the start or end.'; }
      if (preg_match('/[<>"\'\p{Cc}]/u', $label)) { return 'Labels can\'t contain < > " \' or control characters.'; }
      if (preg_match_all('/./su', $label) > 32) { return 'Use at most 32 characters.'; }
      return '';
  }
  // case-insensitive key for spotting duplicate tags; without mbstring only ASCII letters fold
  function ui_labelKey(string $label) : string {
      return function_exists('mb_strtolower') ? mb_strtolower($label, 'UTF-8') : strtolower($label);
  }

  /* --- Mining pool labels ---

     A block carries coinbase_tag: the printable runs the loader lifted out of the
     coinbase script. By convention that identifies the pool, but it is not a name.
     It arrives as "/avian-sv2/yyz/" or "pool.rplant.xyz" with extranonce debris
     around it, and the debris changes from block to block. So an operator maps a
     substring to a name on the admin Labels page, and every page that shows a pool
     resolves through here.

     Matching is case-insensitive substring, longest pattern first. Longest-first is
     what makes the answer independent of insertion order: there is no priority
     field to maintain, and a pool that must beat another only needs the more
     specific pattern. Equal-length patterns fall back to comparing the patterns, so
     the result is deterministic either way. */
  function ui_poolKey(string $match) : string { return ui_labelKey(trim($match)); }

  // '' when a new match pattern is acceptable, otherwise the message for the admin
  function ui_poolMatchError(string $match) : string {
      if ($match === '') { return 'Enter the text to match in the coinbase tag.'; }
      if (!preg_match('//u', $match)) { return 'The pattern is not valid UTF-8 text.'; }
      if ($match !== trim($match)) { return 'Remove the spaces at the start or end.'; }
      if (preg_match('/\p{Cc}/u', $match)) { return 'The pattern cannot contain control characters.'; }
      /* Two characters is the floor because a one-character pattern matches most of
         the chain and would quietly relabel every other pool. < > " ' are allowed
         here, unlike in a label: a coinbase tag can contain them, and every use of
         a pattern escapes it on the way out. */
      $n = preg_match_all('/./su', $match);
      if ($n < 2) { return 'Use at least 2 characters: a single character would match almost every block.'; }
      if ($n > 64) { return 'Use at most 64 characters.'; }
      return '';
  }

  /* Read once per request. The collection holds one document per named pool, so a
     page that resolves a tag for every row of a table still makes one query. */
  function ui_getPoolMap() : array {
      static $map = null;
      if (!is_null($map)) { return $map; }
      $map = array();
      try {
          foreach (db_getPools() as $p) {
              $m = isset($p->_id)  ? (string)$p->_id  : '';
              $n = isset($p->name) ? (string)$p->name : '';
              if ($m === '' || $n === '') { continue; }
              $map[] = ['match' => $m, 'name' => $n,
                        'color_ix' => isset($p->color_ix) ? (int)$p->color_ix : null];
          }
      } catch (Throwable $e) {
          /* A page that shows a pool column is not a page about pools. If the
             lookup fails, every caller falls back to the raw tag. */
          $map = array();
          return $map;
      }
      usort($map, function ($a, $b) {
          $d = strlen($b['match']) - strlen($a['match']);
          return $d !== 0 ? $d : strcmp($a['match'], $b['match']);
      });
      return $map;
  }

  // The mapped pool this coinbase tag belongs to, or null when none matches.
  function ui_poolMatch($tag) {
      $tag = (string)$tag;
      if ($tag === '') { return null; }
      $hay = ui_labelKey($tag);
      foreach (ui_getPoolMap() as $p) {
          if (strpos($hay, $p['match']) !== false) { return $p; }
      }
      return null;
  }

  // The pool this coinbase tag belongs to, or '' when none is mapped.
  function ui_poolName($tag) : string {
      $p = ui_poolMatch($tag);
      return is_null($p) ? '' : $p['name'];
  }

  /* --- Pool colours ---

     A named pool gets a colour so a reader can pick it out of a long column
     without reading every badge. The colour is recall, never identity: the name
     is on the badge and in the chart legend, and two pools may share a colour,
     so nothing asks anyone to tell pools apart by colour alone. That is not a
     shortcut. Eight hues is the most that stays separable under protanopia and
     deuteranopia, and no set of eight survives the all-pairs test that applies
     when any two of them can sit side by side -- which is exactly a table
     column. So the colour assists the name; it does not replace it.

     The default eight are a categorical set: distinct hues, not the shades of
     one. "chart_colors" is deliberately not reused for this -- it ships as a
     single-hue ramp, right for ordered shares in a doughnut and useless for
     telling one pool from another. An operator who wants their own set puts it
     in "pool_colors". */
  function ui_getPoolPalette() : array {
      global $settings;
      static $pal = null;
      if (!is_null($pal)) { return $pal; }
      $pal = array();
      if (isset($settings['pool_colors']) && is_array($settings['pool_colors'])) {
          foreach ($settings['pool_colors'] as $c) {
              if (is_string($c) && ui_isCssColor($c)) { $pal[] = $c; }
          }
      }
      if (count($pal) === 0) {
          /* Eight hues, validated as a categorical palette against white: all
             inside the lightness band, above the chroma floor, every one over
             3:1 on the page, and the closest neighbouring pair still 7.7 apart
             under simulated deuteranopia (23.3 for a full-colour reader).

             They are darker than the categorical set they came from because a
             badge puts text on top of the colour. A mark only has to be seen at
             3:1; text on it has to be read at 4.5:1, and the undarkened blue
             managed 4.52:1 with black and 4.36:1 with white -- so neither ink
             was legible on it. Each hue is stepped down until white clears
             4.5:1, and the order is then the one that keeps neighbouring slots
             furthest apart; darkening alone had left two of them at 14.8, under
             the 15 a full-colour reader needs. */
          $pal = ['#ae5c7b', '#008300', '#2976d2', '#c1552b',
                  '#15875e', '#d14342', '#6250d6', '#9f6c00'];
      }
      return $pal;
  }

  /* The colour slot a pool holds. Stored on the pool when it was named, so it
     survives a rename and stays the same on every page. Pools named before this
     existed have no slot, and fall back to a hash of the name -- stable, and
     the same answer on every page, but free to collide with another pool. */
  function ui_poolColor($name, $color_ix = null) : string {
      $pal = ui_getPoolPalette();
      $n   = count($pal);
      if ($n === 0) { return ''; }
      if (!is_null($color_ix) && (int)$color_ix >= 0) { return $pal[((int)$color_ix) % $n]; }
      $name = (string)$name;
      if ($name === '') { return ''; }
      return $pal[crc32(ui_labelKey($name)) % $n];
  }

  /* Black or white, whichever the badge's own background can carry. Computed
     rather than fixed, because the palette is an operator setting: a light
     yellow needs dark text and the shipped default contains one.

     Both contrast ratios are worked out and the better one wins, rather than
     comparing luminance against the 0.179 crossover. The crossover is where the
     two are equal in theory, but neither ink is pure -- the dark one is #0b0b0b
     -- so near the middle it picks the wrong one. On the default palette's blue
     it chose black at 4.46:1, just under the 4.5:1 that small text needs, where
     white gives 4.71:1. */
  function ui_poolInk(string $hex) : string {
      $l = ui_srgbLuminance($hex);
      if (is_null($l)) { return '#ffffff'; }
      $dark  = ui_srgbLuminance('#0b0b0b');
      $light = 1.0;
      $vs_dark  = ($l + 0.05) / ($dark + 0.05);
      $vs_light = ($light + 0.05) / ($l + 0.05);
      return $vs_dark >= $vs_light ? '#0b0b0b' : '#ffffff';
  }

  /* sRGB relative luminance, the quantity WCAG contrast is built from, or null
     when the colour cannot be measured. Hex and rgb()/rgba() are measured; a CSS
     keyword is not, and its badge falls back to white text -- which the settings
     templates say, because a keyword naming a pale colour would be the one way
     to get an unreadable badge. */
  function ui_srgbLuminance(string $color) {
      $v = trim($color);
      $rgb = null;
      if (preg_match('/^rgba?\(\s*([0-9.]+)[\s,]+([0-9.]+)[\s,]+([0-9.]+)/i', $v, $m)) {
          $rgb = [(float)$m[1], (float)$m[2], (float)$m[3]];
      } else {
          $h = ltrim($v, '#');
          if (strlen($h) === 3) { $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2]; }
          if (strlen($h) === 8) { $h = substr($h, 0, 6); }   // #rrggbbaa
          if (preg_match('/^[0-9a-fA-F]{6}$/', $h)) {
              $rgb = [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
          }
      }
      if (is_null($rgb)) { return null; }
      $l = 0.0;
      foreach ([0.2126, 0.7152, 0.0722] as $i => $w) {
          $c = max(0.0, min(255.0, $rgb[$i])) / 255;
          $l += $w * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4));
      }
      return $l;
  }

  // style="" for a badge in this pool's colour, or '' when there is no palette
  function ui_poolBadgeStyle(string $color) : string {
      if ($color === '') { return ''; }
      return " style='background-color:".h($color).";color:".h(ui_poolInk($color))."'";
  }

  /* The one grey that means "no pool here". Unnamed tags and untagged blocks
     share it, in the table and in the chart, so the doughnut reads as how much
     of the window is attributed and how much is still waiting for a name. */
  function ui_poolGrey() : string { return '#aeada6'; }

  // The pool name, or the raw tag shortened to fit a cell, or '' for a block with
  // no tag at all. Callers that render HTML want ui_poolCell instead.
  function ui_poolLabel($tag, int $max = 24) : string {
      $name = ui_poolName($tag);
      if ($name !== '') { return $name; }
      /* ldr_coinbaseTag only ever keeps printable bytes, so this strip changes
         nothing the loader wrote. It is here because the field is in the database,
         where an operator or an older tool could have put anything, and the value
         goes into a title attribute. */
      $tag = trim(preg_replace('/\p{Cc}/u', '', (string)$tag));
      if ($tag === '') { return ''; }
      $chars = preg_split('//u', $tag, -1, PREG_SPLIT_NO_EMPTY);
      if (is_array($chars) && count($chars) > $max) {
          return implode('', array_slice($chars, 0, $max)).'...';
      }
      return $tag;
  }

  /* The mining cache's raw-tag rows, merged into the pools they resolve to. This
     happens at render, not in the loader that writes the cache: resolving earlier
     would mean a name edited on the Labels page stayed invisible until the next
     loader run, which is the one thing an operator notices immediately.

     Rows resolving to the same name merge. A tag with no mapping stands alone under
     its own text -- that is what shows an operator there is still a pool to name --
     and blocks with no tag at all collect under one row. */
  function ui_mergePoolRows($rows) : array {
      $out = array();
      foreach ((is_array($rows) || is_object($rows)) ? $rows : [] as $r) {
          if (!is_object($r)) { continue; }
          $tag   = isset($r->tag) ? (string)$r->tag : '';
          $p     = ui_poolMatch($tag);
          $name  = is_null($p) ? '' : $p['name'];
          $named = ($name !== '');
          $key   = $named ? 'n:'.ui_labelKey($name) : 't:'.$tag;
          if (!isset($out[$key])) {
              $o = new stdClass();
              $o->label  = $named ? $name : ui_poolLabel($tag);
              $o->named  = $named;
              $o->color  = $named ? ui_poolColor($name, $p['color_ix']) : '';
              $o->tag    = $tag;      // one example tag, for the hover
              $o->tags   = array();   // every tag that merged into this row
              $o->blocks = 0;
              $o->coins  = @cdec(0);
              $out[$key] = $o;
          }
          $out[$key]->blocks += isset($r->blocks) ? (int)$r->blocks : 0;
          if (isset($r->coins_dec)) { $out[$key]->coins += @cdec($r->coins_dec); }
          if ($tag !== '' && !in_array($tag, $out[$key]->tags, true)) { $out[$key]->tags[] = $tag; }
      }
      $out = array_values($out);
      usort($out, function ($a, $b) { return $b->blocks <=> $a->blocks ?: strcmp($a->label, $b->label); });
      return $out;
  }

  /* The pool that mined most of an address's blocks, from the cache's pool_tags list.

     Merged by resolved pool name BEFORE the winner is picked, and that order is the
     whole point. The cache keys this list by raw tag, and a pool whose tag carries a
     per-block extranonce contributes one entry of one block each. Reading the list
     as it stands therefore makes every tag a tie, and "most blocks" degenerates into
     whichever tag sorts first -- a pool with one block beating a pool with ten.
     Merging first gives the pools their real weights.

     Blocks with no tag are skipped rather than allowed to win. They are the absence
     of an identity, not a competitor for it: an address with 30 untagged blocks and
     20 from one pool is still that pool's payout address, and answering "no tag"
     would hide the only identification available. The per-block truth is not lost --
     the blocks table and the block page each show their own block's tag, and the
     pool table counts untagged blocks as a row of their own. */
  function ui_dominantPoolTag($pool_tags) : string {
      foreach (ui_mergePoolRows($pool_tags) as $r) {
          if ($r->tag !== '') { return $r->tag; }
      }
      return '';
  }

  /* One cell of pool attribution, shared by the blocks table, the block page and
     both mining tables so the four read alike. A named pool gets a badge; an
     unnamed tag is shown raw, muted and shortened, with the whole of it on hover --
     which is also how an operator finds what to add on the Labels page. */
  function ui_poolCell($tag, string $badge_class = 'badge-info') : string {
      $tag  = preg_replace('/\p{Cc}/u', '', (string)$tag);   // never into an attribute
      $p    = ui_poolMatch($tag);
      if (!is_null($p)) {
          $style = ui_poolBadgeStyle(ui_poolColor($p['name'], $p['color_ix']));
          $cls   = $style === '' ? ' '.$badge_class : '';   // the palette can be emptied
          return "<span class='badge".$cls."'".$style." title='".h($tag)."'>".h($p['name'])."</span>";
      }
      if (trim($tag) === '') { return "<span class='grey-text'>&mdash;</span>"; }
      return "<span class='grey-text small' title='".h($tag)."'>".h(ui_poolLabel($tag))."</span>";
  }

  // Utilities
    function milliseconds() {
        $mt = explode(' ', microtime());
        return ((int)$mt[1]) * 1000 + ((int)round($mt[0] * 1000));
    }
    function bytesToGb($bytes, $dec_precision = 3){
        $gbs = cdec($bytes)/1073741824;
        return dflt($gbs, $dec_precision);
    }
    function normalizeSi($value, $dec_precision = 3){
        $res = new stdClass();
        try {
            if ($value >= 1000000000000000000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000000000000000000,$dec_precision);
                $res->dimension = "Y";
            } else if ($value >= 1000000000000000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000000000000000,$dec_precision);
                $res->dimension = "Z";
            } else if ($value >= 1000000000000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000000000000,$dec_precision);
                $res->dimension = "E";
            } else if ($value >= 1000000000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000000000,$dec_precision);
                $res->dimension = "P";
            } else if ($value >= 1000000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000000,$dec_precision);
                $res->dimension = "T";
            } else if ($value >= 1000000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000000,$dec_precision);
                $res->dimension = "G";
            } else if ($value >= 1000000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value, $dec_precision)/1000000,$dec_precision);
                $res->dimension = "M";
            } else if ($value >= 1000) {
                $res->origin = $value;
                $res->value = dflt(cdec($value/1000, $dec_precision ),$dec_precision);
                $res->dimension = "k";
            } else {
                $res->origin = $value;
                $res->value = is_int($value) ? $value : dflt(cdec($value),$dec_precision);
                $res->dimension = "";
            }
        } catch (Exception $ex) {
            $res->origin = "---";
            $res->value = "err";
            $res->dimension = "";
        }
        return $res;
    }
    /*
     * normalizeSiToScale() for a metric that may be absent.
     *
     * A missing reading used to be represented by the bare string "-.---", while a
     * present one is an object. Callers then read ->value on both, which PHP 8 makes
     * a warning on a string and - when assigning - a fatal Error that catch(Exception)
     * does not catch. A host without swap therefore turned the admin dashboard
     * endpoint into a 500. The placeholder keeps the shape of a real reading so
     * ->value and ->dimension are always safe to touch.
     */
    function ui_siOrPlaceholder($bytes, string $scale = "G", int $dec_precision = 3) : stdClass {
        if (is_null($bytes)) {
            $res = new stdClass();
            $res->origin = null;
            $res->value = "-.---";
            $res->dimension = "";
            return $res;
        }
        return normalizeSiToScale($bytes, $scale, $dec_precision);
    }

    /* "1.503 GB" for a reading, "-.--- B" when the metric is absent. */
    function ui_siText($o, int $dec_precision = 3) : string {
        if (!is_object($o) || !isset($o->value)) { return "-.--- B"; }
        $v = is_numeric($o->value) ? fpp($o->value, $dec_precision) : $o->value;
        return $v . " " . ($o->dimension ?? "") . "B";
    }

    function normalizeSiToScale($value, $scale, $dec_precision = 3){
        $res = new stdClass();
        try {
            if ($scale == "Y" || $scale == "y") {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000000000000000000,$dec_precision);
                $res->dimension = "Y";
            } else if ($scale == "Z" || $scale == "z")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000000000000000,$dec_precision);
                $res->dimension = "Z";
            } else if ($scale == "E" || $scale == "e")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000000000000,$dec_precision);
                $res->dimension = "E";
            } else if ($scale == "P" || $scale == "p")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000000000,$dec_precision);
                $res->dimension = "P";
            } else if ($scale == "T" || $scale == "t")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000000,$dec_precision);
                $res->dimension = "T";
            } else if ($scale == "G" || $scale == "g")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000000,$dec_precision);
                $res->dimension = "G";
            } else if ($scale == "M" || $scale == "m")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000000,$dec_precision);
                $res->dimension = "M";
            } else if ($scale == "K" || $scale == "k")  {
                $res->origin = $value;
                $res->value = dflt(cdec($value)/1000,$dec_precision);
                $res->dimension = "k";
            } else {
                $res->origin = $value;
                $res->value = dflt(cdec($value),$dec_precision);
                $res->dimension = "";
            }
        } catch (Exception $ex) {
            $res->origin = "---";
            $res->value = "err";
            $res->dimension = "";
        }
        return $res;
    }
    function timediffToParts($timediff){
        $res = new stdClass();
        $res->string = "";
        if ($timediff >= 0 ) {
            (int)$res->days = floor($timediff/86400);
            (int)$res->hours = floor(($timediff-($res->days*86400))/3600);
            (int)$res->minutes = floor(($timediff-($res->days*86400) - ($res->hours*3600))/60);
            (int)$res->seconds = floor($timediff-($res->days*86400) - ($res->hours*3600) - ($res->minutes*60));
            $res->diff = $timediff;
            if ($res->days > 0){$res->string = $res->string." ".$res->days."d ";}
            $res->string = $res->string.str_pad($res->hours,2,'0', STR_PAD_LEFT);
            $res->string = $res->string.":".str_pad($res->minutes,2,'0', STR_PAD_LEFT);
            $res->string = $res->string.":".str_pad($res->seconds,2,'0', STR_PAD_LEFT);
        } else {
            (int)$res->days =-1;
            (int)$res->hours=-1;
            (int)$res->minutes=-1;
            (int)$res->seconds =-1;
            (int)$res->diff = -1;
            $res->string = "N/A";
        }
        return $res;
    }
    function splitFloat($number, $precision, $decimals = 8){
        $result = new stdClass();
        if (gettype($number) != "object" && is_numeric($number)){
            if ($number<0) { $mult = -1; } else { $mult = 1; }                         
            $r_number   = round($number*$mult,$precision)*$mult;                 
            (string)$result->whole    = "0";                                           
            (string)$result->fraction = "00000000";                                    
            $wn = floor($r_number*$mult);                                                
            (string)$result->whole = $wn*$mult;
            (string)$result->fraction= substr(number_format(round($r_number-$wn*$mult,$precision)*$mult,$precision,'.',''),2);
            $result->fraction = str_pad(substr($result->fraction,0,$decimals),$decimals,'0', STR_PAD_RIGHT);
            $result->number = (float)($result->whole.".".$result->fraction);
            (string)$result->string = ((int)$result->fraction == 0) ?  (string)$result->whole : $result->whole.".".$result->fraction;
        } else if (gettype($number) == "object") {
            if (get_class($number) == "MongoDB\BSON\Decimal128"){
                $result->number           = $number;
                $result->string             = number_format((string) $number, $precision,".",""); 
                $s = explode(".",$result->string);
                if (count($s)>1){
                    (string)$result->whole    = $s[0];
                    (string)$result->fraction = $s[1];
                    $result->fraction = str_pad(substr($result->fraction,0,$decimals),$decimals,'0', STR_PAD_RIGHT);
                } else {
                    (string)$result->whole = "-";
                    (string)$result->fraction = "--";
                }
            } else if (get_class($number) == "Decimal\Decimal"){
                $result->number           = $number;
                $result->string             = (string) $number->round($precision)->toFixed($decimals); 
                $s = explode(".",$result->string);
                if (count($s)>1){
                    (string)$result->whole    = $s[0];
                    (string)$result->fraction = $s[1];
                    $result->fraction = str_pad(substr($result->fraction,0,$decimals),$decimals,'0', STR_PAD_RIGHT);
                } else {
                    (string)$result->whole    = $s[0];
                    (string)$result->fraction = str_pad('',$decimals,'0', STR_PAD_RIGHT);
                }
            } else {
                $result->number           = $number;
                (string)$result->whole    = "-";
                (string)$result->fraction = "--";
                $result->string             = ""; 
            }

        } else {
            //var_dump($number);
            $result->number           = $number;
            (string)$result->whole    = "-";
            (string)$result->fraction = "--";
            $result->string           = "";
        }
        return $result;
    }
    function getIpEndpointInfo($ip){
        $res = new stdClass();
        $res->endpoint = null;
        $res->version = null;
        $res->ip = null;
        $res->port = null;

        preg_match('/^(.*):([0-9]*)$/', $ip, $parts);
        if (count($parts)>0){
            $res->endpoint = $parts[0];
            $res->ip = $parts[1];
            $res->port = (int)$parts[2];
            substr_count($res->ip, ':')>0 ? $res->version = 6 : $res->version = 4;
        }
        return $res;
    }
    /* True when a peer address is one the public internet can reach, and so one
       this explorer may publish. A private-range peer is the operator's own
       infrastructure -- a second node on the LAN, a VPN mesh, a pool backend --
       and printing it on a public page maps that network for anyone reading, as
       well as putting an unroutable address in the addnode list.

       filter_var does the range work, which is why this is not hand-rolled CIDR
       arithmetic: NO_PRIV_RANGE covers 10/8, 172.16/12, 192.168/16 and fc00::/7;
       NO_RES_RANGE covers 0/8, 127/8, 169.254/16, 240/4, ::1 and fe80::/10. It
       does not cover 100.64/10, which is both carrier-grade NAT and where
       Tailscale puts its mesh, so that one is checked here.

       An address that is not an IP literal at all -- .onion, .i2p, .cjdns -- is
       reachable by someone and is kept. getIpEndpointInfo leaves the brackets on
       an IPv6 address and filter_var rejects those, so they come off first. */
    function ui_isPublicPeerAddress($ip){
        if (empty($ip)) { return false; }
        $ip = trim((string)$ip, "[]");
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) { return true; }
        if (filter_var($ip, FILTER_VALIDATE_IP,
                       FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $n = ip2long($ip);
            if ($n !== false && ($n & 0xffc00000) === 0x64400000) { return false; }
        }
        return true;
    }
    function hex2rgba($color, $opacity = false) {
 
        $default = 'rgb(0,0,0)';
     
        //Return default if no color provided
        if(empty($color))
              return $default; 
     
        //Sanitize $color if "#" is provided 
            if ($color[0] == '#' ) {
                $color = substr( $color, 1 );
            }
     
            //Check if color has 6 or 3 characters and get values
            if (strlen($color) == 6) {
                    $hex = array( $color[0] . $color[1], $color[2] . $color[3], $color[4] . $color[5] );
            } else if ( strlen( $color ) == 3 ) {
                    $hex = array( $color[0] . $color[0], $color[1] . $color[1], $color[2] . $color[2] );
            } else {
                    return $default;
            }
     
            //Convert hexadec to rgb
            $rgb =  array_map('hexdec', $hex);
     
            //Check if opacity is set(rgba or rgb)
            if($opacity){
                if(abs($opacity) > 1) {$opacity = 1.0;}
                $output = 'rgba('.implode(",",$rgb).','.$opacity.')';
            } else {
                $output = 'rgb('.implode(",",$rgb).')';
            }
     
            //Return rgb(a) color string
            return $output;
    }
    function hex2bytes($hexString){
        $len=strlen($hexString);
        $bytes="";
        for ($i=0;$i<$len;$i=$i+2){
            $charnum=hexdec(substr($hexString,$i,2));
            $bytes.=chr($charnum);
        }
    
        return $bytes;
    }
    function set_null() {
        return null;
    }
    function set_NAN() {
        return "'NaN'";
    }
    function set_zero() {
        return 0;
    }
    function uriEncode($string){
        $res = strtr($string,[
            '!' => '%21',
            "#" => '%23',
            "$" => '%24',
            "%" => '%25',
            "&" => "%26",
            "'" => "%27",
            "(" => '%28',
            ")" => '%29',
            '*' => '%2A',
            "+" => '%2B',
            "," => '%2C',
            "/" => '%2F',
            ":" => '%3A',
            ";" => '%3B',
            "=" => '%3D',
            "?" => '%3F',
            "@" => '%40',
            "[" => '%5B',
            "]" => '%5D',
        ]);
        return $res;
    }
    function clearWebParameter($string){
        return strtr($string,["_"=>""," "=>"","."=>"",","=>"","!"=>"","\\"=>"","'"=>"","\""=>"","{"=>"","}"=>"",":"=>"",";"=>""]);
    }

    /**
     * Sanitize input from GET or POST parameters while maintaining case sensitivity.
     * 
     * @param string $inputName The name of the GET or POST parameter.
     * @param string $method The method of the request, either "get" or "post".
     * @return string Sanitized input.
     */
    function sanitizeInput($inputName, $method = 'post') {
        $inputType = strtolower($method) === 'post' ? INPUT_POST : INPUT_GET;
        $value = filter_input($inputType, $inputName, FILTER_UNSAFE_RAW);
        // Arrays and missing parameters become "", so no operator can reach a query.
        if (!is_string($value)) return '';
        // What FILTER_SANITIZE_STRING did: drop NUL bytes and tags, encode quotes.
        $value = strip_tags(str_replace("\0", '', $value));
        $value = str_replace(["'", '"'], ['&#39;', '&#34;'], $value);
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

  // UI functions

    function ui_getRootURL() : string {
        global $settings;
        if (isset($settings["explorer_address"]) && !empty($settings["explorer_address"])){
            return $settings["explorer_address"];
        } else {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            return $scheme . '://' . $_SERVER['HTTP_HOST'];
        }
    }

    function ui_getCoinName() : string{
        global $settings;
        if (isset($settings["coin_name"]) && !empty($settings["coin_name"])){
            return $settings["coin_name"];
        } else {
            return strtoupper($settings["coin_symbol"]);
        }
    }

    function ui_getCanonical(): string {
        global $settings;
        // let's set canoncal to cookie_path
        if (isset($settings['cookie_domain']) && !empty($settings['cookie_path']) 
            && isset($settings['cookie_path']) && !empty($settings['cookie_path'])) {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $uri = $_SERVER['REQUEST_URI'];
                $canonical = $scheme . '://' . $settings['cookie_domain'] . $settings['cookie_path']. strtok((string)$uri, '#');
            return htmlspecialchars($canonical, ENT_QUOTES);
        }


        // Detect scheme
        $https = $_SERVER['HTTPS'] ?? '';
        $scheme = (!empty($https) && $https !== 'off') ? 'https' : 'http';

        // Host (falls back if not set)
        $host = $_SERVER['HTTP_HOST'];

        // Path + query
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        // strip fragments (#hash) — not part of canonical
        $uri = strtok($uri, '#');

        return htmlspecialchars($scheme . '://' . $host . $uri, ENT_QUOTES);
    }

    function ui_getCanonicalRootURL(){
        global $settings;
        if (isset($settings['cookie_domain']) && !empty($settings['cookie_path']) 
            && isset($settings['cookie_path']) && !empty($settings['cookie_path'])) {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $canonicalRoot = $scheme . '://' . $settings['cookie_domain'] . $settings['cookie_path'];
            return $canonicalRoot;
        }

                // Detect scheme
        $https = $_SERVER['HTTPS'] ?? '';
        $scheme = (!empty($https) && $https !== 'off') ? 'https' : 'http';

        // Host (falls back if not set)
        $host = $_SERVER['HTTP_HOST'];
        return htmlspecialchars($scheme . '://' . $host, ENT_QUOTES);
    }

    // Visitor country as reported by Cloudflare (CF-IPCountry), "" when absent or not a
    // real ISO code (Cloudflare uses XX for unknown and T1 for Tor).
    function ui_GetVisitorCountry(): string {
        $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
        return (preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'XX') ? $cc : '';
    }

    // True when the visitor must go through TCF consent (EU, EEA, UK, Switzerland).
    // An unknown country counts as in scope. settings "consent_countries" overrides the list.
    function ui_ConsentRequired(): bool {
        global $settings;
        $cc = ui_GetVisitorCountry();
        if ($cc === '') return true;
        $countries = $settings['consent_countries'] ?? [
            'AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT',
            'LU','MT','NL','PL','PT','RO','SK','SI','ES','SE',   // EU
            'IS','LI','NO',                                       // EEA
            'GB','CH',                                            // UK GDPR, Swiss FADP
        ];
        return in_array($cc, $countries, true);
    }

    function ui_GetWaterfallAdsData(): stdClass {
        global $settings;

        $ads_data = new stdClass;
        $ads_data->enabled = false;

        if (isset($settings["ads_enabled"])&&!$settings["ads_enabled"]){
            return $ads_data;
        }

        if (isset($settings["ads_priority"]) && !empty($settings["ads_priority"]) && is_array($settings["ads_priority"])){
            $ads_data->priority = $settings["ads_priority"];
        } else {
            return $ads_data;
        }
        
        if (isset($settings["ads_config"])&&!empty($settings["ads_config"])&&is_array($settings["ads_config"])){
            if (in_array("sevio", $ads_data->priority)) {
                if (isset($settings["ads_config"]["sevio_account_id"]) && !empty($settings["ads_config"]["sevio_account_id"]) &&
                    isset($settings["ads_config"]["sevio_inventory_id"]) && !empty($settings["ads_config"]["sevio_inventory_id"])){
                    $ads_data->sevio_account_id = $settings["ads_config"]["sevio_account_id"];
                    $ads_data->sevio_inventory_id = $settings["ads_config"]["sevio_inventory_id"];
                } else {
                    $ads_data->priority = array_values(array_diff($ads_data->priority, ["sevio"]));
                }
            }
            if (in_array("adsense", $ads_data->priority)){
                if (isset($settings["ads_config"]["adsense_client_id"])&&!empty($settings["ads_config"]["adsense_client_id"])){
                    $ads_data->adsense_client_id = $settings["ads_config"]["adsense_client_id"];
                } else {
                    $ads_data->priority = array_values(array_diff($ads_data->priority, ["adsense"]));
                }
            }
            if (count($ads_data->priority)==0){
                return $ads_data;
            }
            if (isset($settings["ads_config"]["units"]) && !empty($settings["ads_config"]["units"]) && is_array($settings["ads_config"]["units"])){
                $units = new stdClass;
                foreach ($settings["ads_config"]["units"] as $unit_id => $unit_config){
                    $units->$unit_id = new stdClass;
                    if (in_array("sevio",$ads_data->priority)){
                        if (isset($unit_config["sevio_id"]) && !empty($unit_config["sevio_id"])){
                            $units->$unit_id->sevio_id = $unit_config["sevio_id"];
                        }
                    }
                    if (in_array("bitmedia",$ads_data->priority)){
                        if (isset($unit_config["bitmedia_id"]) && !empty($unit_config["bitmedia_id"])){
                            $units->$unit_id->bitmedia_id = $unit_config["bitmedia_id"];
                        }
                    }
                    if (in_array("adsense",$ads_data->priority)){
                        if (isset($unit_config["adsense_id"]) && !empty($unit_config["adsense_id"])){
                            $units->$unit_id->adsense_id = $unit_config["adsense_id"];
                        }
                    }
                }
                $ads_data->units = $units;
                $ads_data->enabled = true;
            } else {
                return $ads_data;
            }
        } else {
            return $ads_data;
        }
        return $ads_data;
    }

    function ui_GetAdsData(){
        global $settings;
        $ads_data = new stdClass;
        $ads_data->enabled = false;
       
        $providers = ui_getAdsProviders();
        if (count($providers) > 0){
            $name=_pickAdvertiser($providers);
            if (is_null($name)||empty($name)){
                return $ads_data;
            }
            $ads_data=$providers[$name];
            $ads_data->provider = $name;
            if (isset($ads_data->fallback)){
                $ads_data->fallback_data = _validateBitmedia($settings["ads_providers"][$ads_data->fallback]);
            }
            $ads_data->enabled = true;
        }
        return $ads_data;
    }

    function ui_getAdsProviders(){
        $ads_providers = array();
        global $settings;
        if (ui_getAdsActivationStatus()){
            if (!isset($settings["ads_providers"]) || empty($settings["ads_providers"])){
                return $ads_providers;
            }
            
            foreach ($settings["ads_providers"] as $provider => $provider_settings) {
                if (isset($provider_settings["weight"]) && $provider_settings["weight"] > 0){
                    $pd = ui_validateAdsProvider($provider, $provider_settings);
                    if ($pd != null){
                        $ads_providers[$provider] = $pd;
                    }
                }
            }
        }
        return $ads_providers;
    }

    function ui_validateAdsProvider($provider, $provider_settings){
        switch ($provider) {
            case "adsense":
                return _validateAdSense($provider_settings);
                break;
            case "bitmedia":
                return _validateBitmedia($provider_settings);    
                break;
            case "sevio":
                return _validateSevio($provider_settings);
                break;
            case "adcash":
                return _validateAdcash($provider_settings);
                break;
            case "infolinks":
                return _validateInfolinks($provider_settings);
                break;
            default:
                break;
        }

        return null;
    }

    function _validateAdSense($provider_settings){
        $provider_data = new stdClass;
        $provider_data->weight = $provider_settings["weight"];
        // client_id is required
        if (!isset($provider_settings["client_id"]) || empty($provider_settings["client_id"])){
            return null;
        }
        $provider_data->client_id = $provider_settings["client_id"];

        // units are required
        if (!isset($provider_settings["units"]) || !is_array($provider_settings["units"]) || count($provider_settings["units"]) == 0){
            return null;
        }

        $provider_data->units = new stdClass;
        $units = $provider_settings["units"];
        if (!isset($units["l_desk_728"])||empty($units["l_desk_728"])||!isset($units["l_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->l_desk_728 = $units["l_desk_728"];
        }
        if (!isset($units["r_desk_728"])||empty($units["r_desk_728"])||!isset($units["r_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->r_desk_728 = $units["r_desk_728"];
        }
        if (!isset($units["l_mob_320"])||empty($units["l_mob_320"])||!isset($units["l_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->l_mob_320 = $units["l_mob_320"];
        }
        if (!isset($units["m_mob_320"])||empty($units["m_mob_320"])||!isset($units["m_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->m_mob_320 = $units["m_mob_320"];
        }
        if (!isset($units["r_mob_320"])||empty($units["r_mob_320"])||!isset($units["r_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->r_mob_320 = $units["r_mob_320"];
        }

        return $provider_data;
    }

    function _validateSevio($provider_settings){
        $provider_data = new stdClass;
        $provider_data->weight = $provider_settings["weight"];
        
        // sevio_account_id and sevio_inventory_id are required
        if (!isset($provider_settings["sevio_account_id"]) || empty($provider_settings["sevio_account_id"] || 
            !isset($provider_settings["sevio_inventory_id"]) || empty($provider_settings["sevio_inventory_id"]))){
            return null;   
        }
        
        $provider_data->sevio_account_id = $provider_settings["sevio_account_id"];
        $provider_data->sevio_inventory_id = $provider_settings["sevio_inventory_id"];
        // units are required
        if (!isset($provider_settings["units"]) || !is_array($provider_settings["units"]) || count($provider_settings["units"]) == 0){
            return null;
        }

        $provider_data->units = new stdClass;
        $units = $provider_settings["units"];
        if (!isset($units["l_desk_728"])||empty($units["l_desk_728"])||!isset($units["l_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->l_desk_728 = $units["l_desk_728"];
        }
        if (!isset($units["r_desk_728"])||empty($units["r_desk_728"])||!isset($units["r_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->r_desk_728 = $units["r_desk_728"];
        }
        if (!isset($units["l_mob_320"])||empty($units["l_mob_320"])||!isset($units["l_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->l_mob_320 = $units["l_mob_320"];
        }
        if (!isset($units["m_mob_320"])||empty($units["m_mob_320"])||!isset($units["m_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->m_mob_320 = $units["m_mob_320"];
        }
        if (!isset($units["r_mob_320"])||empty($units["r_mob_320"])||!isset($units["r_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->r_mob_320 = $units["r_mob_320"];
        }
        if (isset($provider_settings["fallback"]) && !empty($provider_settings["fallback"])){
            $provider_data->fallback = $provider_settings["fallback"];
        }

        return $provider_data;
    }

    function _validateBitmedia($provider_settings){
        $provider_data = new stdClass;
        $provider_data->weight = $provider_settings["weight"];

        // units are required
        if (!isset($provider_settings["units"]) || !is_array($provider_settings["units"]) || count($provider_settings["units"]) == 0){
            return null;
        }

        $provider_data->units = new stdClass;
        $units = $provider_settings["units"];
        if (!isset($units["l_desk_728"])||empty($units["l_desk_728"])||!isset($units["l_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->l_desk_728 = $units["l_desk_728"];
        }
        if (!isset($units["r_desk_728"])||empty($units["r_desk_728"])||!isset($units["r_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->r_desk_728 = $units["r_desk_728"];
        }
        if (!isset($units["l_mob_320"])||empty($units["l_mob_320"])||!isset($units["l_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->l_mob_320 = $units["l_mob_320"];
        }
        if (!isset($units["m_mob_320"])||empty($units["m_mob_320"])||!isset($units["m_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->m_mob_320 = $units["m_mob_320"];
        }
        if (!isset($units["r_mob_320"])||empty($units["r_mob_320"])||!isset($units["r_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->r_mob_320 = $units["r_mob_320"];
        }

        return $provider_data;
    }

    function _validateAdcash($provider_settings){
        $provider_data = new stdClass;
        $provider_data->weight = $provider_settings["weight"];

        // units are required
        if (!isset($provider_settings["units"]) || !is_array($provider_settings["units"]) || count($provider_settings["units"]) == 0){
            return null;
        }

        $provider_data->units = new stdClass;
        $units = $provider_settings["units"];
        if (!isset($units["l_desk_728"])||empty($units["l_desk_728"])||!isset($units["l_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->l_desk_728 = $units["l_desk_728"];
        }
        if (!isset($units["r_desk_728"])||empty($units["r_desk_728"])||!isset($units["r_desk_728"]["id"])){
            return null;
        } else {
            $provider_data->units->r_desk_728 = $units["r_desk_728"];
        }
        if (!isset($units["l_mob_320"])||empty($units["l_mob_320"])||!isset($units["l_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->l_mob_320 = $units["l_mob_320"];
        }
        if (!isset($units["m_mob_320"])||empty($units["m_mob_320"])||!isset($units["m_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->m_mob_320 = $units["m_mob_320"];
        }
        if (!isset($units["r_mob_320"])||empty($units["r_mob_320"])||!isset($units["r_mob_320"]["id"])){
            return null;
        } else {
            $provider_data->units->r_mob_320 = $units["r_mob_320"];
        }

        return $provider_data;
    }

    function _validateInfolinks($provider_settings){
        $provider_data = new stdClass;
        $provider_data->weight = $provider_settings["weight"];
        if (!isset($provider_settings["infolinks_pid"]) || is_null($provider_settings["infolinks_pid"]) ||
            !isset($provider_settings["infolinks_wsid"]) || is_null($provider_settings["infolinks_wsid"])){
            return null;
        }

        $provider_data->infolinks_pid = $provider_settings["infolinks_pid"];
        $provider_data->infolinks_wsid = $provider_settings["infolinks_wsid"];

        return $provider_data;
    }

    function _pickAdvertiser($providers): ?string {
        // Calculate the total sum of weights
        $total = 0;
        
        foreach ($providers as $name => $provider_settings) {
            $total += $provider_settings->weight;
        }
        if ($total <= 0) {
            return null;
        }

        // Get a random value between 1 and total
        $rand = mt_rand(1, $total);

        // Walk through the advertisers until threshold is reached
        $cumulative = 0;
        foreach ($providers as $name => $provider_settings) {
            $cumulative += $provider_settings->weight;
            if ($rand <= $cumulative) {
                return $name;
            }
        }

        // Should never reach here if inputs are valid
        return null;
    }

    function ui_checkMagicNumber($number){
        global $settings;
        if (is_string($number) && $number !== '' && !empty($settings["magic_key"]) && hash_equals((string)$settings["magic_key"], $number)){
            return true;
        } else {
            return false;
        }
    }
    function ui_getAdsActivationStatus(){
        global $settings;
        if (!isset($settings["ads_enabled"]) || !$settings["ads_enabled"]){
            return false;
        }
        if (isset($settings["subscription_enabled"]) && $settings["subscription_enabled"]){
            $exp_ts = strtotime($settings["subscription_endtime"]);
            if (time() > $exp_ts) {
                if (isset($settings["ads_enabled"]) && $settings["ads_enabled"]){
                    return true;
                }
            }
        } else {
            if (isset($settings["ads_enabled"]) && $settings["ads_enabled"]){
                return true;
            }
        }
        return false;
    }

    function ui_getExpiredStatus(){
        global $settings;

        if (isset($settings["subscription_enabled"]) && $settings["subscription_enabled"]){
            $exp_ts = strtotime($settings["subscription_endtime"]);
            if (time() > $exp_ts + 1*7*24*60*60) {
              // expired more than two weeks, redirect to expired page (to be done)
              return "complete";
            } else if (time() > $exp_ts) {
              // expired less than two weeks, stop syncing
              if (isset($settings["ads_enabled"]) && $settings["ads_enabled"]){
                return "no";
              }
              return "yes";
            } else if (time() > $exp_ts - 7*24*60*60) {
              return "soon";
            }
        } else {
            return "no";
        }
    }

    function ui_GetDaemonVersionHumanReadable($ver) : string {
        if (is_numeric($ver)){
            $ver = str_pad($ver,8,"0",STR_PAD_LEFT);
            $ver_hr = intval(substr($ver,0,2)).".".intval(substr($ver,2,2)).".".intval(substr($ver,4,2)).".".intval(substr($ver,6,2));
            return $ver_hr;
        } else {
            return $ver;
        }
    }

    /* The bucket width for a movement chart, from an untrusted query parameter.
     *
     * The caller used to cast and hope. A cast cannot fail, so a missing or
     * non-numeric value became 0 -- which asks the server for a modulus by zero
     * and then steps the gap-filling loop by zero seconds, i.e. forever. Anything
     * outside a sane range falls back to a day.
     */
    function ui_ClampChartGranularity($gp, $default_sec = 86400) {
        $sec = (int)$gp;
        if ($sec < 60 || $sec > 31536000) { return (int)$default_sec; }
        return $sec;
    }

    /* Which query answers a page of the blocks list.
     *
     * The list is sorted newest-first and a MongoDB skip walks and discards, so a
     * deep page costs the whole prefix. Capping the skip bounds that, but the capped
     * region is the OLD end of the chain -- exactly where "Last" points -- so a plain
     * clamp lands the reader an arbitrary 100,000 blocks from the tip instead.
     *
     * Pages near the far end are reached from the other sort order instead, where
     * they are a skip of a few rather than millions. Only the middle stays clamped,
     * and nothing navigates there by clicking.
     *
     * $rec is the ROW COUNT, not the highest index. Returns direction, skip and limit;
     * an "asc" plan must have its rows reversed so the page still reads newest-first.
     */
    function ui_PlanBlockPage($rec, $skip, $limit, $cap = 100000) {
        $rec   = max(0, (int)$rec);
        $skip  = max(0, (int)$skip);
        $limit = max(0, (int)$limit);
        $plan  = array("dir" => "desc", "skip" => $skip, "limit" => $limit, "clamped" => false);
        if ($limit === 0 || $rec === 0) { $plan["limit"] = 0; return $plan; }

        if ($skip <= $cap) { return $plan; }

        $from_end = $rec - $skip - $limit;
        if ($from_end < 0) {
            /* Runs past block 0: a partial final page. Take only what is there --
               note a limit of 0 means "no limit" to MongoDB, never an empty result. */
            $tail = $limit + $from_end;
            return array("dir" => "asc", "skip" => 0, "limit" => max(0, $tail), "clamped" => false);
        }
        if ($from_end <= $cap) {
            return array("dir" => "asc", "skip" => $from_end, "limit" => $limit, "clamped" => false);
        }
        return array("dir" => "desc", "skip" => $cap, "limit" => $limit, "clamped" => true);
    }

    /* The proof-of-work algorithm a block was mined with, for chains that mine with
     * more than one. Returns null for chains that do not configure it, which is every
     * chain by default -- callers render nothing at all in that case.
     *
     * settings["pow_algos"] is a list of eras, each starting at a block timestamp:
     *
     *   "pow_algos" => [
     *       "version_bit" => 16,
     *       "eras" => [
     *           ["from_time" => 0,          "algos" => ["X16R"]],
     *           ["from_time" => 1638847406, "algos" => ["X16RT", "MinotaurX"]],
     *       ],
     *   ]
     *
     * Within an era the version bit selects between algos[0] (clear) and algos[1]
     * (set); an era naming one algo ignores the bit entirely.
     *
     * Eras are keyed on time, not height, because that is how the consensus rules
     * themselves activate: Avian's UPGRADE_X16RT_SWITCH and UPGRADE_DUAL_ALGO are
     * nTimestamp values, so there is no height to key on without hard-coding one that
     * is only true for one chain.
     *
     * This deliberately does not use the daemon's own `powtype` field. That field is
     * derived from the same version bit, so it cannot see the single-algo era before
     * the fork and reports Avian's first ~274,000 blocks as X16RT when they are X16R.
     * Reading the era from configuration is both cheaper -- no RPC call, and both
     * inputs are already in every BLOCKS document -- and more accurate.
     */
    function ui_GetBlockPowAlgo($block_version, $block_time_sec) {
        global $settings;
        if (!isset($settings["pow_algos"]) || !is_array($settings["pow_algos"])) { return null; }
        $cfg = $settings["pow_algos"];
        if (!isset($cfg["eras"]) || !is_array($cfg["eras"]) || count($cfg["eras"]) == 0) { return null; }
        if (is_null($block_time_sec) || !is_numeric($block_time_sec)) { return null; }

        /* The latest era the block is at or past. Scanned rather than assumed ordered:
           an operator hand-editing settings.php will eventually list these out of
           order, and silently relabelling a chain's history is a worse outcome than
           walking a two-element array. */
        $era = null;
        foreach ($cfg["eras"] as $candidate) {
            if (!is_array($candidate)) { continue; }
            if (!isset($candidate["algos"]) || !is_array($candidate["algos"]) || count($candidate["algos"]) == 0) { continue; }
            $from = isset($candidate["from_time"]) ? (int)$candidate["from_time"] : 0;
            if ((int)$block_time_sec < $from) { continue; }
            if (is_null($era) || $from >= $era["from"]) {
                $era = array("from" => $from, "algos" => array_values($candidate["algos"]));
            }
        }
        if (is_null($era)) { return null; }
        if (count($era["algos"]) == 1) { return (string)$era["algos"][0]; }

        $bit = isset($cfg["version_bit"]) ? (int)$cfg["version_bit"] : -1;
        if ($bit < 0 || $bit > 31 || is_null($block_version) || !is_numeric($block_version)) {
            /* A multi-algo era whose discriminator we cannot evaluate. Saying nothing
               is right: naming the first algo would be a guess presented as a fact. */
            return null;
        }
        return (string)(((int)$block_version & (1 << $bit)) != 0 ? $era["algos"][1] : $era["algos"][0]);
    }

    /* The algorithm names of the era a timestamp falls in, in the order the operator
       listed them, so a split rendered from them keeps a stable column order instead
       of reshuffling every time the counts cross over. Empty when unconfigured. */
    function ui_GetPowAlgoNames($at_time = null) {
        global $settings;
        if (!isset($settings["pow_algos"]["eras"]) || !is_array($settings["pow_algos"]["eras"])) { return array(); }
        if (is_null($at_time)) { $at_time = time(); }
        $era = null;
        foreach ($settings["pow_algos"]["eras"] as $candidate) {
            if (!is_array($candidate) || !isset($candidate["algos"]) || !is_array($candidate["algos"])) { continue; }
            $from = isset($candidate["from_time"]) ? (int)$candidate["from_time"] : 0;
            if ((int)$at_time < $from) { continue; }
            if (is_null($era) || $from >= $era["from"]) {
                $era = array("from" => $from, "algos" => array_values($candidate["algos"]));
            }
        }
        return is_null($era) ? array() : $era["algos"];
    }

    /* Tally of blocks per algorithm -> rows of {name, blocks, percent}.
     *
     * Rows come out in the order the operator listed the algorithms, so they keep
     * their place between refreshes instead of swapping every time two roughly even
     * algorithms cross over. A configured algorithm that found nothing is kept at
     * zero deliberately: a stalled algorithm is worth seeing, and dropping its row
     * would make the chain look like it only ever had one.
     *
     * Returns an empty array when nothing was counted, which is every chain that does
     * not configure settings["pow_algos"] -- the caller then renders nothing at all.
     */
    function ui_BuildPowAlgoSplit($algo_blocks, $at_time = null) {
        $res = array();
        if (!is_array($algo_blocks)) { return $res; }
        $total = array_sum($algo_blocks);
        if ($total <= 0) { return $res; }

        $ordered = ui_GetPowAlgoNames($at_time);
        /* Anything counted but not configured still gets a row. It should not happen,
           but losing blocks out of a percentage silently is worse than an odd label. */
        foreach (array_keys($algo_blocks) as $seen){
            if (!in_array($seen, $ordered, true)) { array_push($ordered, $seen); }
        }
        foreach ($ordered as $name){
            $n_blk = array_key_exists($name, $algo_blocks) ? (int)$algo_blocks[$name] : 0;
            $row = new stdClass();
            $row->name    = (string)$name;
            $row->blocks  = $n_blk;
            $row->percent = round(100 * $n_blk / $total, 1);
            $row->badge   = ui_GetPowAlgoBadgeClass($name, $at_time);
            array_push($res, $row);
        }
        return $res;
    }

    /* Badge class for an algorithm, so two algorithms are told apart at a glance in
     * a list rather than read word by word.
     *
     * The default cycle deliberately skips success / warning / danger: the blocks
     * list already spends those three on the confirmations badge in the next column,
     * and one colour carrying two meanings on one row is worse than a duller palette.
     * An operator who wants them anyway can say so:
     *
     *   "badges" => ["X16RT" => "badge-info", "MinotaurX" => "badge-warning"],
     *
     * Every variant is defined by the skin from its own tokens, so this follows a
     * custom skin instead of hard-coding colours that would clash with one.
     */
    function ui_GetPowAlgoBadgeClass($algo, $at_time = null) {
        global $settings;
        $allowed = array("badge-primary","badge-secondary","badge-success","badge-danger",
                         "badge-warning","badge-info","badge-light","badge-dark","badge-default");

        if (isset($settings["pow_algos"]["badges"]) && is_array($settings["pow_algos"]["badges"])
            && isset($settings["pow_algos"]["badges"][$algo])) {
            $want = (string)$settings["pow_algos"]["badges"][$algo];
            /* An unrecognised class is ignored rather than emitted: an unstyled word
               on the page reads as a rendering fault, not as a configuration typo. */
            if (in_array($want, $allowed, true)) { return $want; }
        }

        $cycle = array("badge-info","badge-dark","badge-secondary","badge-default","badge-primary");
        $names = ui_GetPowAlgoNames($at_time);
        $ix = array_search($algo, $names, true);
        if ($ix === false) { $ix = 0; }
        return $cycle[$ix % count($cycle)];
    }

    /* The algo as a badge, or "" when the chain does not configure one. One renderer
       so the blocks list and the block page cannot drift, and so the escaping of the
       operator-supplied algo name happens in exactly one place. */
    function ui_GetBlockPowAlgoTag($block_version, $block_time_sec, $extra_class = "mx-1") {
        $algo = ui_GetBlockPowAlgo($block_version, $block_time_sec);
        if (is_null($algo) || $algo === "") { return ""; }
        $safe = htmlspecialchars($algo, ENT_QUOTES, "UTF-8");
        $cls  = ui_GetPowAlgoBadgeClass($algo, $block_time_sec);
        return "<span class='blocklist-algo badge ".$cls." ".$extra_class."' title='Mined with ".$safe."'>".$safe."</span>";
    }

    /* ---- Difficulty bands ---------------------------------------------------
     *
     * Some chains step difficulty between regimes instead of retargeting
     * smoothly: a floor low enough that a CPU finds a block at once, a reset
     * ladder climbing back by fixed multiples, the ordinary retargeted range.
     * Each regime is recorded in the block itself, as the difficulty it was
     * found at, so a block says which regime produced it without reference to
     * its neighbours.
     *
     * Deliberately not read from the gap to the previous block, which is how
     * these mechanisms are usually described and the wrong way to measure them.
     * A block timestamp is only loosely ordered -- consensus accepts one some
     * way ahead of the node's clock and otherwise asks only that it beat the
     * median of the last eleven -- so during exactly the bursts worth counting,
     * neighbouring timestamps run backwards. And a gap describes the job a
     * miner was offered, not the job that was done: a regime pitched so high
     * that nobody can mine it yields no blocks at all, so a band for it reads
     * zero however it is defined, and is better left out of the configuration
     * than shown as a permanent row of noughts.
     *
     * Bands are ranges, never equality tests. The stored difficulty has been
     * rounded to settings["processing_precision"], and these constants are
     * small: a floor of 0.0019999 is stored as 0.00 on a two-decimal chain.
     * "Below 0.01" holds either way; "equals 0.0019999" would empty the column
     * the moment the chain changed the constant or the operator the precision.
     */
    /* The rungs of a ladder that multiplies by $base each step, starting at 1.
     *
     * Generated, never configured. A reset ladder climbs until it catches the
     * real difficulty, so how far it runs on a given day is a property of the
     * chain and not something an operator should be editing into settings.php
     * and revisiting whenever hashrate moves.
     *
     * Generation stops at the first rung whose decimal string no longer
     * survives a round trip through a float. That is where the loader and this
     * function would start to disagree: the daemon's difficulty arrives as a
     * JSON number, so the stored value passed through a PHP float on its way
     * in, and past about fourteen significant digits a float renders in
     * scientific notation and loses its tail. For base 4 that cap falls at
     * 4^24, so the list runs to 7.04e13 -- some sixteen million times the top
     * of Cheetahcoin's ladder, and well past any difficulty a chain of this
     * kind reaches. Below the cap each rung is a power of two and therefore
     * exact in both representations.
     */
    function ui_DifficultyLadderRungs($base) {
        $res = array();
        if (!is_numeric($base) || (int)$base < 2) { return $res; }
        $b = @cdec((string)(int)$base);
        $v = @cdec("1");
        if (is_null($b) || is_null($v)) { return $res; }
        while (true) {
            $str = (string)$v;
            if ((string)(float)$str !== $str) { break; }
            array_push($res, $v);
            $v = $v * $b;
        }
        return $res;
    }

    function ui_GetDifficultyBands() {
        global $settings;

        /* Memoised. The mining cache classifies every block of the last 24 hours,
           and on a chain that mines eight thousand in a day, re-reading settings
           and rebuilding a Decimal per bound per block is pure waste. settings.php
           is read once per request, so there is nothing to invalidate. */
        static $cached = null;
        if (!is_null($cached)) { return $cached; }
        $cached = array();

        if (!isset($settings["difficulty_bands"]["bands"])
            || !is_array($settings["difficulty_bands"]["bands"])) { return $cached; }

        foreach ($settings["difficulty_bands"]["bands"] as $cfg) {
            if (!is_array($cfg)) { continue; }
            $name = isset($cfg["name"]) ? trim((string)$cfg["name"]) : "";
            if ($name === "") { continue; }

            $has_from = isset($cfg["from"]) && is_numeric($cfg["from"]);
            $has_to   = isset($cfg["to"])   && is_numeric($cfg["to"]);
            /* "power_of" => 4 names a ladder: every difficulty of the form 4^k.
               Expanded to its exact rungs here rather than tested arithmetically,
               so the database can match them with $in and both windows read the
               one list. It is a bound in its own right -- the list is finite --
               and may be combined with from and to, in which case all hold. */
            $has_pow  = isset($cfg["power_of"]) && is_numeric($cfg["power_of"])
                        && (int)$cfg["power_of"] == $cfg["power_of"]
                        && (int)$cfg["power_of"] >= 2;
            /* A band bounded in no way at all matches every block and swallows
               every band listed after it. Dropped rather than rendered: a column
               that quietly absorbed the whole chain reads as a fault in the
               explorer, not as a typo in settings.php. */
            if (!$has_from && !$has_to && !$has_pow) { continue; }

            $from = $has_from ? @cdec((string)$cfg["from"]) : null;
            $to   = $has_to   ? @cdec((string)$cfg["to"])   : null;
            if (!is_null($from) && !is_null($to) && $from >= $to) { continue; }

            $values = null;
            if ($has_pow) {
                $values = ui_DifficultyLadderRungs((int)$cfg["power_of"]);
                if (count($values) == 0) { continue; }
            }

            $band = new stdClass();
            $band->name   = $name;
            $band->from   = $from;   // inclusive; null is open below
            $band->to     = $to;     // exclusive; null is open above
            /* The same bounds as digits, for the database to compare against a
               Decimal128 field. Taken from the rounded Decimal and not from the
               operator's literal, so the window counted here and the window
               counted in the database cannot classify one block two ways. */
            $band->from_s = is_null($from) ? null : (string)$from;
            $band->to_s   = is_null($to)   ? null : (string)$to;
            $band->values = $values;   // ladder rungs, or null for a plain range
            /* The rungs as the loader would have written them: cmdec() is the
               same call that stored every difficulty in BLOCKS, so these strings
               carry the same scale as the values they will be matched against,
               and the match holds whether the server compares decimals by value
               or by representation. */
            $band->values_s = null;
            if (!is_null($values)) {
                $band->values_s = array();
                foreach ($values as $rung) { array_push($band->values_s, (string)@cmdec($rung)); }
            }
            /* The same rungs a third time, rendered at processing_precision and
               keyed for lookup, for the window counted in PHP.
               php-decimal keeps trailing zeros in its string form and compares
               precision as well as value, so a stored 4194304.00000000 and a
               rung 4194304 are one number wearing two strings and are not equal
               under == . Rendering both at one fixed scale reduces the test to a
               string compare that neither scale nor precision can fool. Derived
               from values_s, so these are the very numbers the database matches,
               and keyed rather than listed so classifying a block costs one hash
               probe instead of a walk down the ladder. */
            $band->values_f = null;
            if (!is_null($band->values_s)) {
                $band->values_f = array();
                foreach ($band->values_s as $rung_s) {
                    $rf = @cdec($rung_s);
                    if (is_null($rf)) { continue; }
                    $band->values_f[$rf->toFixed((int)$settings["processing_precision"])] = true;
                }
            }
            array_push($cached, $band);
        }
        return $cached;
    }

    /* The band a block's difficulty falls in, or null when the chain configures
       none, when the block records no difficulty, or when the value lands in a
       gap the bands leave. The first listed band that contains the value wins,
       so an operator can order from the bottom up and let the last run open. */
    function ui_GetBlockDifficultyBand($difficulty) {
        global $settings;
        if (is_null($difficulty)) { return null; }
        $bands = ui_GetDifficultyBands();
        if (count($bands) == 0) { return null; }

        $d = @cdec($difficulty);
        if (is_null($d)) { return null; }
        /* Rungs are matched on the fixed-scale rendering, not with == .
         *
         * Comparing two Decimals with == compares their precision as well as
         * their value, and the two sides arrive by different routes: cdec()
         * builds $d from the stored Decimal128 with no precision argument, so it
         * carries php-decimal's default, while a rung is built from a numeric
         * string and carries arbitrary_precision. Equal value, unequal
         * precision, and == was false for every rung of every block, always --
         * so a ladder band could never match, and its blocks fell through to
         * whichever later band was open enough to take them. On Cheetahcoin that
         * put a reset's entire output in Normal while the database, which
         * matches numerically, counted it as Reset: one card, two answers.
         *
         * $d_key is built on demand, so a chain configuring no ladder pays
         * nothing for any of this.
         */
        $d_key = null;
        foreach ($bands as $band) {
            if (!is_null($band->from) && $d <  $band->from) { continue; }
            if (!is_null($band->to)   && $d >= $band->to)   { continue; }
            if (!is_null($band->values_f)) {
                if (is_null($d_key)) { $d_key = $d->toFixed((int)$settings["processing_precision"]); }
                if (!isset($band->values_f[$d_key])) { continue; }
            }
            return $band->name;
        }
        return null;
    }

    /* Badge colour for a band. The default cycle is the one the algorithm split
     * uses and skips success / warning / danger for the same reason: the blocks
     * list spends those three on the confirmations badge, and one colour with
     * two meanings is worse than a duller palette. A chain whose bands really do
     * read good / neutral / bad will want them anyway, and says so:
     *
     *   "badges" => ["Cheetah" => "badge-success", "Normal" => "badge-warning"],
     *
     * Every variant is defined by the skin from its own tokens, so a custom skin
     * carries through instead of being overridden by a hard-coded colour.
     */
    function ui_GetDifficultyBandBadgeClass($band_name) {
        global $settings;
        $allowed = array("badge-primary","badge-secondary","badge-success","badge-danger",
                         "badge-warning","badge-info","badge-light","badge-dark","badge-default");

        if (isset($settings["difficulty_bands"]["badges"])
            && is_array($settings["difficulty_bands"]["badges"])
            && isset($settings["difficulty_bands"]["badges"][$band_name])) {
            $want = (string)$settings["difficulty_bands"]["badges"][$band_name];
            /* An unrecognised class is ignored rather than emitted: an unstyled
               word on the page reads as a rendering fault, not a typo. */
            if (in_array($want, $allowed, true)) { return $want; }
        }

        $cycle = array("badge-info","badge-dark","badge-secondary","badge-default","badge-primary");
        $ix = 0;
        foreach (ui_GetDifficultyBands() as $n => $band) {
            if ($band->name === $band_name) { $ix = $n; break; }
        }
        return $cycle[$ix % count($cycle)];
    }

    /* Two windows of per-band tallies -> rows of {name, badge, blocks_24h,
     * percent_24h, blocks_7d, percent_7d}.
     *
     * Rows come out in the order the operator listed the bands, which on these
     * chains is also the order of the ladder, so the table reads bottom-up and
     * keeps its shape between refreshes instead of reshuffling whenever two
     * bands cross over. A configured band that found nothing is kept at zero:
     * on a chain whose reset ladder fires every few days, the interesting fact
     * is often that a band is empty today.
     *
     * Percentages are of their own window, not of each other. The two columns
     * are counted over different spans and a seven-day column that straddles a
     * reset is not seven times the day's -- which is the point of showing both.
     *
     * Empty when neither window counted anything, and the caller then renders
     * no card at all rather than a table of noughts.
     */
    function ui_BuildDifficultyBandSplit($blocks_24h, $blocks_7d) {
        $res = array();
        if (!is_array($blocks_24h)) { $blocks_24h = array(); }
        if (!is_array($blocks_7d))  { $blocks_7d  = array(); }

        $bands = ui_GetDifficultyBands();
        if (count($bands) == 0) { return $res; }

        $total_24h = array_sum($blocks_24h);
        $total_7d  = array_sum($blocks_7d);
        if ($total_24h <= 0 && $total_7d <= 0) { return $res; }

        foreach ($bands as $band) {
            $n24 = array_key_exists($band->name, $blocks_24h) ? (int)$blocks_24h[$band->name] : 0;
            $n7d = array_key_exists($band->name, $blocks_7d)  ? (int)$blocks_7d[$band->name]  : 0;
            $row = new stdClass();
            $row->name        = (string)$band->name;
            $row->badge       = ui_GetDifficultyBandBadgeClass($band->name);
            $row->blocks_24h  = $n24;
            $row->percent_24h = $total_24h > 0 ? round(100 * $n24 / $total_24h, 1) : 0;
            $row->blocks_7d   = $n7d;
            $row->percent_7d  = $total_7d  > 0 ? round(100 * $n7d / $total_7d, 1)  : 0;
            array_push($res, $row);
        }
        return $res;
    }

    /* An operator-supplied string from settings["difficulty_bands"], trimmed, or
       the given default. The card's heading and its footnote are both
       configuration because what a band means is the chain's business and not
       the explorer's: the sentence that belongs under a reset ladder says
       nothing useful about a chain banded some other way, and the wording can
       then be corrected without a deploy. Returned raw; the caller escapes. */
    function ui_GetDifficultyBandsLabel($key, $default = "") {
        global $settings;
        if (!isset($settings["difficulty_bands"][$key])
            || !is_string($settings["difficulty_bands"][$key])) { return $default; }
        $v = trim($settings["difficulty_bands"][$key]);
        return $v === "" ? $default : $v;
    }

    function getSkinName(){
        global $settings;
        if (array_key_exists("explorer_skin",$settings)){
            return $settings["explorer_skin"];
        } else {
            return "solus-skin";
        }
    }
    function aggregateVins($vins){
        $res = array();
        foreach($vins as $vin){
            if (array_key_exists($vin->vin_address,$res)){
                $res[$vin->vin_address] = rpp(rpp($res[$vin->vin_address]) + rpp($vin->vin_amount));
            } else {
                $res[$vin->vin_address] = rpp($vin->vin_amount);
            }
        }
        return $res;
    }
    function aggregateVouts($vouts){
        $res = array();
        foreach($vouts as $vout){
            if (array_key_exists($vout->vout_address,$res)){
                $res[$vout->vout_address] = rpp(rpp($res[$vout->vout_address]) + rpp($vout->vout_amount));
            } else {
                $res[$vout->vout_address] = rpp($vout->vout_amount);
            }
        }
        return $res;
    }
    function getCollateralAmount(){ // old
        global $settings;
        global $rpc;

        $res = @cdec(0);
        $mc = $settings["masternode_collateral"];
        if ($mc == -1 && isset($settings["variable_collateral"])) {
            $bh = rpc_getblockcount();
            $res = 0;
            $vc = $settings["variable_collateral"];
            foreach ($vc as $key => $val){
                if ($bh >= $key){
                    if (is_numeric($val)){
                        $res = @cdec($val);
                    } else if (is_array($val)){
                            $res = $val;
                    }
                    break;  
                }
            }
        } else {
            $res = $mc;
        }
        return $res;
    }
    function ui_getCollateralAmounts(int $height){
        global $settings;
        $res = null;

        $mn_conf = ui_getMasternodeConfig($height);
        if (!is_null($mn_conf)){
            $res = array();
            foreach ($mn_conf["tiers"] as $tier_name=>$tier_conf){
                $res[$tier_name] = $tier_conf["collateral_amount"];
            }
        }
        return $res;
    }
    function ui_getMasternodesCount(int $height){
        global $settings;
        $res = null;
        $mn_conf = ui_getMasternodeConfig($height);
        if (!is_null($mn_conf)){
            $mn_methods = null; $mn_filter = null;
            foreach ($mn_conf as $tier_name=>$tier_conf){
                if ($tier_conf["method_set"] != $mn_methods || $tier_conf["tier_filter"] != $mn_filter){

                }
            }
        }

        return $res;
    }
    function ui_getMasternodeConfig(int $height){
        global $settings;
        $res = null;
        if (count($settings["masternode_config"]) > 1){
            foreach ($settings["masternode_config"] as $st_blk=>$conf){
                if ($st_blk <= $height){
                    $mn_conf = $conf;
                    break;
                }
            }
        } 
        return $res;
    }
    function ui_GetUserIpAddress(){
        return client_ip();
    }

    /**
 * Get client connection details + UA-CH (User-Agent Client Hints).
 *
 * The client IP follows client_ip() (trusted_proxies).
 */
    function ui_getClientInfo(): array {
        $res = array();
        // ---- Client & proxy IPs ----
        $remoteIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $res["clientIp"] = client_ip();
        if ($res["clientIp"] !== $remoteIp) {
            $res["proxyIp"] = $remoteIp;
        }

        // ---- Classic UA ----
        $res["user_agent"] = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $browser = ui_GetBrowser();
        $res["browser"]   = $browser["browser"];
        $res["browser_version"]   = $browser["browser_version"];


        // ---- UA-CH headers (raw) ----
        $h = static function(string $key): ?string {
            return $_SERVER[$key] ?? null;
        };

        $secChUa                = $h('HTTP_SEC_CH_UA');                     // e.g. "Chromium";v="126", "Google Chrome";v="126"
        $secChUaMobile          = $h('HTTP_SEC_CH_UA_MOBILE');               // ?1 / ?0
        $secChUaPlatform        = $h('HTTP_SEC_CH_UA_PLATFORM');             // "Windows", "Android", "iOS", "macOS", "Linux"
        $secChUaPlatformVersion = $h('HTTP_SEC_CH_UA_PLATFORM_VERSION');     // "15.6.1", etc.
        //$secChUaArch            = $h('HTTP_SEC_CH_UA_ARCH');                 // "x86", "arm"
        //$secChUaBitness         = $h('HTTP_SEC_CH_UA_BITNESS');              // "64"
        $secChUaModel           = $h('HTTP_SEC_CH_UA_MODEL');                // "Pixel 7" (mobile only)
        //$secChUaFullVersion     = $h('HTTP_SEC_CH_UA_FULL_VERSION');         // "126.0.6478.62"
        //$secChUaFullVersionList = $h('HTTP_SEC_CH_UA_FULL_VERSION_LIST');    // brand list with full versions

        // ---- Parsers ----
        $parseBrands = static function (?string $header): array {
            // From: "Chromium";v="126", "Google Chrome";v="126"
            if (!$header) return [];
            $out = [];
            if (preg_match_all('/"([^"]+)"\s*;\s*v="([^"]+)"/', $header, $m, PREG_SET_ORDER)) {
                foreach ($m as $row) {
                    $out[] = ['brand' => $row[1], 'version' => $row[2]];
                }
            }
            return $out;
        };

        $res["brands"]             = $parseBrands($secChUa);
        // 'full_version'       => $secChUaFullVersion,
        // 'full_version_list'  => $parseBrands($secChUaFullVersionList),
        $res["mobile"]             = ($secChUaMobile === '?1');
        $res["platform"]           = trim($secChUaPlatform, '"') ?? null;
        $res["platform_version"]   = trim($secChUaPlatformVersion, '"') ?? null;
        //'arch'               => trim($secChUaArch ?? '', '"'),
        //'bitness'            => trim($secChUaBitness ?? '', '"'),
        $res["model"]              = trim($secChUaModel, '"') ?? null;
        // raw headers (optional; comment out if you prefer not to keep them)
        // 'raw' => [
        //     'Sec-CH-UA'                    => $secChUa,
        //     'Sec-CH-UA-Full-Version'       => $secChUaFullVersion,
        //     'Sec-CH-UA-Full-Version-List'  => $secChUaFullVersionList,
        //     'Sec-CH-UA-Mobile'             => $secChUaMobile,
        //     'Sec-CH-UA-Platform'           => $secChUaPlatform,
        //     'Sec-CH-UA-Platform-Version'   => $secChUaPlatformVersion,
        //     'Sec-CH-UA-Arch'               => $secChUaArch,
        //     'Sec-CH-UA-Bitness'            => $secChUaBitness,
        //     'Sec-CH-UA-Model'              => $secChUaModel,
        // ],
        

        return $res;
    }

    function ui_GetUserAgent(){
        return $_SERVER['HTTP_USER_AGENT'] ?? null;
    }


    function ui_GetBrowser(): array {
        $ua  = $_SERVER['HTTP_USER_AGENT']     ?? '';
        $ch  = $_SERVER['HTTP_SEC_CH_UA']      ?? '';
        $ch_mob = $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '';
        $ua = trim($ua);
        $ch = trim($ch);

        // Case 1: Nothing set
        if ($ua === '' && $ch === '') {
            return ["browser" => "unset", "browser_version" => null];
        }

        // ---- Prefer Client Hints if available ----
        if ($ch !== '') {
            // Example: "Chromium";v="125", "Google Chrome";v="125", "Not:A-Brand";v="99"
            $brands = [];
            foreach (explode(',', $ch) as $part) {
                if (preg_match('/"([^"]+)";v="([^"]+)"/', $part, $m)) {
                    $brands[$m[1]] = $m[2];
                }
            }

            $browser = 'unknown';
            $version = null;

            $browser = 'unknown';
            foreach ($brands as $brand => $ver) {
                if (stripos($brand, 'Chrome') !== false) {
                    $browser = 'Chrome';
                    $version = $ver;
                    continue;
                } elseif (stripos($brand, 'Chromium') !== false) {
                    if ($browser=='unknown'){
                        $browser = 'Chromium';
                        $version = $ver;
                    }
                    continue;
                } elseif (stripos($brand, 'Safari') !== false) {
                    $browser = 'Safari';
                    $version = $ver;
                    continue;
                } elseif (stripos($brand, 'Firefox') !== false) {
                    $browser = 'Firefox';
                    $version = $ver;
                    continue;
                } elseif (stripos($brand, 'Edge') !== false) {
                    $browser = 'Edge';
                    $version = $ver;
                    continue;
                } elseif (stripos($brand, 'Opera') !== false) {
                    $browser = 'Opera';
                    $version = $ver;
                    continue;
                }
            }

            // Add Mobile if CH indicates so
            if ($ch_mob === '?1') {
                $browser .= ' Mobile';
            }

            return ["browser" => $browser, "browser_version" => $version];
        }

        // ---- Fallback: Parse User-Agent ----
        if ($ua !== '') {
            $browser = 'unknown';

            if (preg_match('/Edg/i', $ua)) {
                $browser = 'Edge';
            } elseif (preg_match('/OPR|Opera/i', $ua)) {
                $browser = 'Opera';
            } elseif (preg_match('/Chrome/i', $ua)) {
                $browser = 'Chrome';
            } elseif (preg_match('/Safari/i', $ua)) {
                $browser = 'Safari';
            } elseif (preg_match('/Firefox/i', $ua)) {
                $browser = 'Firefox';
            } elseif (preg_match('/MSIE|Trident/i', $ua)) {
                $browser = 'Internet Explorer';
            }

            // Detect Mobile
            if (preg_match('/Mobile|Android|iPhone|iPad/i', $ua)) {
                $browser .= ' Mobile';
            }

            return ["browser" => $browser, "browser_version" => null];
        }

        return ['browser' => 'unknown', 'browser_version' => null];
    }

    function getAddressGroupMasternodes($rtype, $rid){
        global $settings;
        (string)$groupid = null;
        if ($rtype == "address"){
            // get groupid by addres
            $ars = db_getAddressData($rid);
            if (count($ars)>0){
                $groupid = $ars[0]->group_id;
            } else {
                return null;
            }
        } else {
            $groupid = $rid;
        }
        try {
            $col = getCollateralAmount(); //2.0.166
            if (is_numeric($col)){
                $mncoll = rpp((float)$col);
            } else if (is_array($col)){
                $mncoll = isset($col["regular"])?$col["regular"]:0;
            }
        }
        catch (Exception $e){
            $mncoll = 0;
        }
    
        // get addresses by groupid
        //$stime = milliseconds();
        if (isset($settings["dip2_support"]) && $settings["dip2_support"]){
            $gal = db_getAddressesByGroupId($groupid,0,0,[],["_id" => 1]);
        } else {
            $gal = db_getAddressesByGroupId($groupid,0,0,['balance' => ['$gte' => $mncoll]]);
        }
        //echo "getAddressesByGroupId time => ".(milliseconds()-$stime)." ms".PHP_EOL;
        
        if (count($gal)>0){
            $mnaddr = array();
            foreach ($gal as $addr){
                $mnaddr[$addr->_id] = $addr;
            }
            $res = new stdClass();
            $res->mns = array();
            $res->states = array();
            try {
                //$stime = milliseconds();
                $mns = ui_getMasternodeStatus();
                //echo "getMasternodeStatus time => ".(milliseconds()-$stime)." ms".PHP_EOL;
            } catch (Exception $e) {}

            if (count($mns)>0){
                foreach ($mns as $mn){
                    if (array_key_exists($mn->addr,$mnaddr)){
                        array_push($res->mns, $mn);  
                        if (array_key_exists($mn->status, $res->states)){
                            $res->states[$mn->status] +=1;
                        } else {
                            $res->states[$mn->status] = 1;
                        }
                    }           
                }
            }
                
            if (count($res->mns)>0){
                return $res;
            } else {
                return null;
            }
        } else {
            return null;
        }

    }
    function getChartColors($number = 1, $opacity = 1.0, $as_array = false){
        global $settings;
        if ($number == 0) {$number = 1;}
        if (array_key_exists("chart_colors",$settings)){
            $colorlist = '';
            $colorarray = array();
            $plen=count($settings["chart_colors"]);
            if ($plen > $number){
                $step=floor(($plen+1)/$number);
            } else {
                $step=1; $number=$plen;
            }
            if ($step < 1){ $step = 1;}
            $n=0;
            for ($i = 0; $i<$number; $i++){
                $colorlist = $colorlist.',"'.hex2rgba($settings["chart_colors"][$n],$opacity).'"';
                array_push($colorarray, hex2rgba($settings["chart_colors"][$n],$opacity));
                $n += $step;
            }
            if ($as_array){
               return $colorarray;
            } else {
               return (trim($colorlist,',')); 
            }
            
        } else {
            return null;
        }

    }
    function getChartColorArray($number = 1){
        global $settings;
        if (array_key_exists("chart_colors",$settings)){
            $colorarray = array();
            $plen=count($settings["chart_colors"]);
            if ($plen > $number){
                $step=floor(($plen+1)/$number);
            } else {
                $step=1; $number=$plen;
            }
            if ($step < 1){ $step = 1;}
            $n=0;
            for ($i = 0; $i<$number; $i++){
                array_push($colorarray,$settings["chart_colors"][$n]);
                $n += $step;
            }
            return $colorarray;
        } else {
            return null;
        }
    }
    function getNamedColor($name){
        global $settings;
        if (array_key_exists("named_colors", $settings)){
            if (array_key_exists($name,$settings["named_colors"])){
                return $settings["named_colors"][$name];
            } else {
                return null;
            }
        } else {
            return null;
        }
    }
    /*
     * Skin colour tokens.
     *
     * Single source of truth for the colours the skin stylesheet paints with.
     * The defaults below are the exact values style-n.css used to hard-code, so a
     * deployment that sets nothing renders identically.
     *
     * Operators override any subset with "skin_colors" in settings.php; a theme
     * stylesheet may still win by declaring its own :root, because these tokens are
     * emitted before the stylesheet links.
     *
     * Note the two different "primary" colours, which is a long-standing trap:
     *   --primary      is the brand blue, used by .primary-color and link hovers
     *   --btn-primary  is the pink action-button accent, NOT the brand colour
     * Bootstrap's .btn-primary is re-skinned to the pink, so matching the brand blue
     * on a button means .primary-color or --primary, not .btn-primary.
     */
    /*
     * Mark the current page as not offering anything worth indexing, optionally
     * with an HTTP status. Must be called BEFORE the header is included, because
     * both the status line and the robots meta are emitted there.
     *
     * Unknown blocks, transactions and addresses used to answer 200 with
     * "index, follow" and a self-referencing canonical. Because the page URLs are
     * query-string based and frozen, that is an unbounded space of distinct,
     * near-duplicate, indexable pages.
     */
    function ui_markNotIndexable($status = null){
        global $meta_robots;
        $meta_robots = "noindex, follow";
        if (!is_null($status) && !headers_sent()){
            http_response_code((int)$status);
        }
    }

    /*
     * True when $addr is a syntactically valid address for this chain.
     *
     * Used to tell "no such address" from "a real address nobody has paid yet":
     * the second is a legitimate page that wallets and coin sites link to, so it
     * answers 200 and merely declines to be indexed, while the first answers 404.
     *
     * The base58check branch deliberately validates the CHECKSUM and length but
     * not the version byte. settings["base58"]["nw_bytes"] describes P2PKH only,
     * and these chains also issue P2SH addresses under a different version -- on
     * Avian the dev-fund address rPC7kPCNPAVnUvQs4fWEvnFwJ4yfKvArXM is one. A
     * version check would call those malformed and 404 a real address. A valid
     * four-byte checksum is already a 1-in-2^32 filter, which is ample here.
     */
    function ui_isWellFormedAddress($addr){
        global $settings;
        if (!is_string($addr) || $addr === "" || strlen($addr) > 120) { return false; }

        // bech32 / segwit, when the chain has it
        if (!empty($settings["segwit"]["supported"]) && !empty($settings["segwit"]["bech32_prefix"])){
            $hrp = $settings["segwit"]["bech32_prefix"];
            if (stripos($addr, $hrp . "1") === 0){
                try {
                    if (function_exists("Bech32\\decodeSegwit")){
                        \Bech32\decodeSegwit($hrp, strtolower($addr));
                        return true;
                    }
                } catch (\Throwable $e) {
                    return false;
                }
                return false;
            }
        }

        $alphabet = isset($settings["base58"]["alphabet"])
            ? $settings["base58"]["alphabet"]
            : "123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz";
        if (strlen($alphabet) !== 58) { return false; }

        // base58 -> bytes, by repeated multiply-add. No bignum needed: every
        // intermediate stays inside a PHP int.
        $bytes = array(0);
        $len = strlen($addr);
        for ($i = 0; $i < $len; $i++){
            $carry = strpos($alphabet, $addr[$i]);
            if ($carry === false) { return false; }   // not an alphabet character
            for ($j = 0; $j < count($bytes); $j++){
                $carry += $bytes[$j] * 58;
                $bytes[$j] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0){
                $bytes[] = $carry & 0xff;
                $carry >>= 8;
            }
        }
        // leading prefix characters are leading zero bytes
        $zero = $alphabet[0];
        for ($i = 0; $i < $len && $addr[$i] === $zero; $i++){ $bytes[] = 0; }

        $raw = "";
        for ($i = count($bytes) - 1; $i >= 0; $i--){ $raw .= chr($bytes[$i]); }
        if (strlen($raw) !== 25) { return false; }    // version + 20 payload + 4 checksum

        $payload  = substr($raw, 0, 21);
        $checksum = substr($raw, 21, 4);
        return hash_equals(substr(hash("sha256", hash("sha256", $payload, true), true), 0, 4), $checksum);
    }

    function ui_getSkinTokenDefaults() : array {
        return [
            // brand and semantic
            "primary"             => "#3d799c",
            "secondary"           => "#6c757d",
            "success"             => "#42a759",
            "info"                => "#79b8c2",
            "info-hover"          => "#5fa0aa",
            "warning"             => "#f5ca4a",
            "danger"              => "#d34f5c",
            "danger-deep"         => "#e30024",
            "light"               => "#f8f9fa",
            "muted"               => "#888",
            "neutral"             => "#adb3b6",
            // surfaces
            "body-background"     => "#eee",
            "footer-border"       => "#fff",   // used by _mix.css
            "navbar"              => "#3f5c80",
            "dark"                => "#3f5c80", // kept as an alias of navbar for forks/custom CSS
            "dark-deep"           => "#0f1722",
            "text-deep"           => "#304864",
            "link"                => "#343a40",
            // action buttons (the pink / blue / navy set)
            "btn-primary"         => "#ff4a67",
            "btn-primary-hover"   => "#ff647c",
            "btn-secondary"       => "#64c3f0",
            "btn-secondary-hover" => "#7bccf2",
            "btn-default"         => "#2d486a",
            "btn-default-hover"   => "#35547c",
            // supporting
            "input-border"        => "#b4c2c9",
            "sidenav-accent"      => "#69adf4",
            "accent-blue"         => "#159ad9",
            "accent-blue-dark"    => "#14799e",
        ];
    }

    /*
     * Accept only values that cannot break out of a <style> block: hex, the
     * rgb/rgba/hsl/hsla functional forms, and bare CSS colour keywords.
     */
    function ui_isCssColor($value) : bool {
        if (!is_string($value)) { return false; }
        $v = trim($value);
        if ($v === "" || strlen($v) > 64) { return false; }
        if (preg_match('/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $v)) { return true; }
        if (preg_match('/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9a-zA-Z.,%\/\s+-]{1,56}\)$/', $v)) { return true; }
        if (preg_match('/^[a-zA-Z]{3,24}$/', $v)) { return true; }
        return false;
    }

    function ui_getSkinTokens() : array {
        global $settings;
        $tokens = ui_getSkinTokenDefaults();
        if (!isset($settings["skin_colors"]) || !is_array($settings["skin_colors"])) {
            return $tokens;
        }
        foreach ($settings["skin_colors"] as $name => $value) {
            // only override tokens the skin actually defines, and only with sane colours
            if (array_key_exists($name, $tokens) && ui_isCssColor($value)) {
                $tokens[$name] = trim($value);
            }
        }
        return $tokens;
    }

    /*
     * Emit the tokens as a nonced :root block. Must be rendered before the
     * stylesheet links so a custom theme stylesheet can still override them.
     */
    function ui_renderSkinTokens() : string {
        global $csp_nonce;
        $decls = "";
        foreach (ui_getSkinTokens() as $name => $value) {
            $decls .= "--" . $name . ":" . $value . ";";
        }
        // chart palette, so charts and CSS can read one palette (see getChartColorArray)
        $i = 1;
        foreach (ui_getChartPalette() as $color) {
            $decls .= "--chart-" . $i . ":" . $color . ";";
            $i++;
        }
        $decls .= "--chart-count:" . ($i - 1) . ";";
        return "<style nonce=\"" . htmlspecialchars((string)$csp_nonce, ENT_QUOTES) . "\">:root{" . $decls . "}</style>";
    }

    /*
     * The operator chart palette, validated. Falls back to the shipped ramp.
     */
    function ui_getChartPalette() : array {
        global $settings;
        $fallback = ["#2f6c90","#3f799c","#4e86a8","#5c93b5","#6ba0c1","#79adce","#88bbda","#96c9e7","#a5d7f4"];
        if (!isset($settings["chart_colors"]) || !is_array($settings["chart_colors"]) || count($settings["chart_colors"]) === 0) {
            return $fallback;
        }
        $out = [];
        foreach ($settings["chart_colors"] as $c) {
            if (ui_isCssColor($c)) { $out[] = trim($c); }
        }
        return count($out) > 0 ? $out : $fallback;
    }

    function getRandomColor(){
        global $settings;
        $rc = str_pad(dechex(random_int(10,245)),2,"0",STR_PAD_LEFT);
        $gc = str_pad(dechex(random_int(10,245)),2,"0",STR_PAD_LEFT);
        $bc = str_pad(dechex(random_int(10,245)),2,"0",STR_PAD_LEFT);

        return '#'.$rc.$gc.$bc;
    }
    function getMarketLink($exchange, $base, $quote){
        global $settings;
        $ex = strtolower($exchange);
        $markets = array();
        
        if (isset($settings['markets'])){
            $markets = $settings['markets'];
            $link = null;
            foreach($markets as $m){
                if (isset($m['exchange']) && $m['exchange']==strtolower($exchange) && $m['base']==$base && $m['quote']==$quote){
                    if (isset($m['link']))  { 
                        $link = $m['link']; 
                    } else {
                        switch ($ex) {
                            case "nonkyc":
                                return "https://nonkyc.io/market/".strtoupper($quote)."_".strtoupper($base);
                                break;
                            case "nestex":
                                // coin first, as the ticker id is: /spot/RIN_USDT
                                return "https://trade.nestex.one/spot/".strtoupper($quote)."_".strtoupper($base);
                                break;
                            case "coinbase-pro":
                                return "https://pro.coinbase.com/trade/".$quote."-".$base;
                                break;
                            case "crypto-bridge":
                                return "https://wallet.crypto-bridge.org/market/BRIDGE.".$quote."_BRIDGE.".$base;
                                break;
                            case "crex24":
                                return "https://crex24.com/exchange/".$quote."-".$base;
                                break;
                            case "graviex":
                                return "https://graviex.net/markets/".strtolower($quote).strtolower($base);
                                break;
                            case "stex":
                                return "https://app.stex.com/ru/trade/pair/".$base."/".$quote;
                                break;
                            case "binance":
                                return "https://api.binance.com/api/v1/ticker/24hr?symbol=".$quote.$base;
                                break;
                            case "escodex":
                                return "https://wallet.escodex.com/market/ESCODEX.".$quote."_ESCODEX.".$base;
                                break;
                            case "bitforex":
                                return "https://www.bitforex.com/en/spot/".strtolower($quote)."_".strtolower($base);
                                break;
                            case "hitbtc":
                                return "https://hitbtc.com/".$quote."-to-".$base;
                                break;
                            case "kukoin":
                                return "https://kukoin.com/trade";
                                break;
                            case "exmo":
                                return "https://exmo.com/en/trade#?pair=".$quote."_".$base;
                                break;
                            case "tradesatoshi":
                                return "https://tradesatoshi.com/Exchange/?market=".$quote."_".$base;
                                break;
                            case "coinexchange":
                                return "https://www.coinexchange.io/market/".$quote."/".$base;
                                break;
                            case "bitfinex":
                                return "https://www.bitfinex.com/SAN/";
                                break;
                            case "poloniex":
                                return "https://poloniex.com/exchange#".strtolower($base)."_".strtolower($quote);
                                break;
                            case "bittrex":
                                return "https://international.bittrex.com/Market/Index?MarketName=".$base."-".$quote;
                                break;
                            case "birake":
                                return "https://trade.birake.com/market/BIRAKE.".$quote."_BIRAKE.".$base;
                                break;
                            case "coinex":
                                return "https://www.coinex.com/exchange?currency=".strtolower($base)."&dest=".strtolower($quote);
                                break;
                            case "livecoin":
                                return "https://www.livecoin.net/en/trading/".strtoupper($quote)."_".strtoupper($base);
                                break;
                            case "mercatox":
                                return "https://mercatox.com/exchange/".strtoupper($quote)."/".strtoupper($base);
                                break;
                            case "bisq":
                                return "https://bisq.network/markets/?currency=".strtolower($quote)."_".strtolower($base);
                                break;
                            case "deliondex":
                                return "https://dex.delion.online/market/DELION.".$quote."_DELION.".$base;
                                break;
                            case "probit":
                                return "https://www.probit.com/app/exchange/".$quote."-".$base;
                                break;
                            case "bitfineon":
                                return "https://exchange.bitfineon.com/trade/".$quote."-".$base;
                                break;
                            case "huobi":
                                return "https://www.huobi.com/exchange/".strtolower($quote)."_".strtolower($base)."/";
                                break;
                            case "southxchange":
                                return "https://www.southxchange.com/Market/Book/".$quote."/".$base;
                                break;
                            case "hotbit":
                                return "https://www.hotbit.io/exchange?symbol=".$quote."_".$base;
                                break;
                            case "altilly":
                                return "https://www.altilly.com/market/".$quote."_".$base;
                                break;
                            case "finexbox":
                                return "https://www.finexbox.com/market/pair/".strtoupper($quote)."-".strtoupper($base).".html";
                                break;
                            case "okex":
                                return "https://www.okex.com/trade-spot/".strtolower($quote)."-".strtolower($base);
                                break;
                            case "vcc":
                                return "https://vcc.exchange/exchange/basic?currency=".strtolower($base)."&coin=".strtolower($quote);
                                break;
                            case "exchangeassets":
                                return "https://exchange-assets.com/en/?market=".strtolower($quote)."_".strtolower($base);
                                break;
                            case "dex-trade":
                                return "https://dex-trade.com/spot/trading/".strtoupper($quote).strtoupper($base);
                                break;
                            default:
                                return null;
                        }
                    }
                    
                }
            }
            return $link;
        } 
    }
    function getGoogleTagId(){
        global $settings;
        if (
            isset($settings["google_tag_id"]) && !empty($settings["google_tag_id"])
            // &&isset($settings["cmp_enabled"]) && $settings["cmp_enabled"])
            ){
            return $settings["google_tag_id"];
        } else {
            return "";
        }
    }
    // Side menu badge ("Operated by", "Hosted by", ...): label, then the logo
    // (or the name when there is no logo), linked when $href is set.
    function ui_RenderMenuBadge($label, $name, $href, $img, $height, $col){
        global $settings;
        if (empty($img) && empty($name)) {
            return;
        }
        $inner = !empty($img)
            ? '<img class="p-0 m-0" src="'.htmlspecialchars($settings["explorer_address"].'/'.ltrim($img, '/')).'" height="'.htmlspecialchars($height).'" alt="'.htmlspecialchars($name ?: $label).'" loading="lazy">'
            : htmlspecialchars($name);
        echo '<div class="col '.$col.'">';
        echo '<p class="pl-2 m-0 py-0">'.htmlspecialchars($label).'</p>';
        if (!empty($href)) {
            echo '<a class="pl-2 m-0 py-0 logo" href="'.htmlspecialchars($href).'" target="_blank" rel="noopener">'.$inner.'</a>';
        } else {
            echo '<span class="pl-2 m-0 py-0 logo">'.$inner.'</span>';
        }
        echo '</div>';
    }
    function getCopyrightYears(){
        $res = new stdClass();
        $res->start = 2019;
        $res->end = (int)date("Y");
        if ($res->start != $res->end) {
            $res->string = $res->start."–".$res->end;
            $res->html = $res->start."&#8209;".$res->end;
        } else {
            $res->string = $res->end;
            $res->html = $res->end;
        }
        return $res;
    }

  // RPC Requests
    function getDaemonInfo(){
        global $settings;
        $res = new stdClass();
        try{
            if ($settings["getinfo_method"] == 'getinfo'){
                $info = rpc_getinfo();
            } else if ($settings["getinfo_method"] == 'getnetworkinfo') {
                $info = rpc_getnetworkinfo();
            }
            $res->status = "ONLINE";
            $res->version = "unknown";
            if(isset($info->version)){ 
                $res->version = ui_GetDaemonVersionHumanReadable($info->version) ;
            } else if (isset($info->client_version)){
                $res->version = ui_GetDaemonVersionHumanReadable($info->client_version) ;
            }
            $res->protocolversion = "unknown";
            if (isset($info->protocolversion)){
                $res->protocolversion = $info->protocolversion;
            } else if(isset($info->protocol_version)){
                $res->protocolversion = $info->protocol_version;
            }
            $res->connections = !isset($info->connections) ? "unknown" : $info->connections;
        } catch (Exception $e) {
            $res->status = "OFFLINE";
            $res->version = "not available";
            $res->protocolversion = "not available";
            $res->connections = "not available";
        }
        return $res;
    }
    function getRpcCoinSupply(){
        global $settings;
        $res = new stdClass();
        try {
            if ($settings["getinfo_method"] == 'getinfo'){
                $info = (array)rpc_getinfo();
            } else if ($settings["getinfo_method"] == 'getnetworkinfo') {
                $info = (array)rpc_getnetworkinfo();
            }
            $res->moneysupply = !isset($info["moneysupply"]) ? "---" : fpp($info["moneysupply"]);
            $res->zerocoinsupply = !isset($info[$settings["z_supply_mark"]]) ? "---" : $info[$settings["z_supply_mark"]]["total"];

        } catch (Exception $ex) {
            $res->moneysupply = "---";
            $res->zerocoinsupply = "---";
        }
        return $res;
    }
    function ui_getMempoolInfo(){
        global $settings;
        $res = new stdClass();
        try {

            $info = rpc_getmempoolinfo();

            $res->size = !isset($info->size) ? "---" : (int)$info->size;
            $res->bytes = !isset($info->bytes) ? "---" : (int)$info->bytes;

        } catch (Exception $ex) {
            $res->size = "---";
            $res->bytes = "---";
        }
        return $res;
    }
    function ui_getMasternodeCount($ignore_cache = true){
        global $settings;
        $res = new stdClass();
        $cache_timeout = 900; // seconds
        $load_from_daemon = false;
        if (!$ignore_cache) {
            $cache = db_getMasternodeCache(time()-$cache_timeout);
            if (count($cache)<1){
                $load_from_daemon = true;
            } else {
                // proceed with cache
                $cache = $cache[0];
                if (isset($cache->count)){
                        $res = $cache->count;
                } else {
                    $load_from_daemon = true;
                }
            }
        } else {
            $load_from_daemon = true;
        }
        if ($load_from_daemon){
            try {
                if (isset($settings['count_masternodes_method'])) {
                    if ($settings['count_masternodes_method'] == 'masternode_count'){
                        $mnc = rpc_masternodecount();
                    } else if ($settings['count_masternodes_method'] == 'getmasternodecount') {
                        $mnc = (array)rpc_getmasternodecount();
                    } else if ($settings['count_masternodes_method'] == 'smartnode_count') {
                        $mnc = (array)rpc_smartnodecount();
                    } else {
                        $mnc = rpc_masternodecount();
                    }
                } else {
                    $mnc = rpc_masternodecount();
                }
                if (is_array($mnc)){
                    if (count($mnc)>1) {
                        if (array_key_exists("total",$mnc)) { $res->total = $mnc["total"]; } else { $res->total = "---"; }
                        if (array_key_exists("enabled",$mnc)) { $res->enabled = $mnc["enabled"]; }else { $res->enabled = "---"; }
                        if (array_key_exists("stable",$mnc)) { $res->stable = $mnc["stable"]; }else { $res->stable = "---"; }
                        if (array_key_exists("inqueue",$mnc)) { $res->inqueue = $mnc["inqueue"]; }else { $res->inqueue = "---"; }
                        if (array_key_exists("ipv4",$mnc)) { $res->ipv4 = $mnc["ipv4"]; }
                        if (array_key_exists("ipv6",$mnc)) { $res->ipv6 = $mnc["ipv6"]; }
                        if (array_key_exists("onion",$mnc)) { $res->onion = $mnc["onion"]; }
                    } else {
                        $res->total = $mnc[0];
                        $res->enabled = "---";
                        $res->stable = "---";
                        $res->inqueue = "---";
                        $res->ipv4 = "---";
                        $res->ipv6 = "---";
                        $res->onion = "---";
                    }
                } else if (is_numeric($mnc)) {
                    $res->total = $mnc;
                    $res->enabled = "---";
                    $res->stable = "---";
                    $res->inqueue = "---";
                    $res->ipv4 = "---";
                    $res->ipv6 = "---";
                    $res->onion = "---";
                    $ml = ui_getMasternodeStatus();
                    if (count($ml)>0){
                        $res->enabled = 0;
                        $res->ipv4 = 0;
                        $res->ipv6 = 0;
                    }
                    foreach($ml as $mn){
                        if($mn->status == "ENABLED"){$res->enabled++;};
                        if($mn->network == "ipv4"){$res->ipv4++;};
                        if($mn->network == "ipv6"){$res->ipv6++;};
                    }
                } else if (is_object($mnc)) {
                    if (isset($mnc->total)) { $res->total = $mnc->total; } else { $res->total = "---"; }
                    if (isset($mnc->enabled)) { $res->enabled = $mnc->enabled; }else { $res->enabled = "---"; }
                    if (isset($mnc->stable)) { $res->stable = $mnc->stable; }else { $res->stable = "---"; }
                    if (isset($mnc->inqueue)) { $res->inqueue = $mnc->inqueue; }else { $res->inqueue = "---"; }
                    if (isset($mnc->ipv4)) { $res->ipv4 = $mnc->ipv4; }
                    if (isset($mnc->ipv6)) { $res->ipv6 = $mnc->ipv6; }
                    if (isset($mnc->onion)) { $res->onion = $mnc->onion; }
                    if (isset($mnc->detailed)){ $res->detailed = $mnc->detailed; }
                } else {
                    $res->total = "---";
                    $res->enabled = "---";
                    $res->stable = "---";
                    $res->inqueue = "---";
                    $res->ipv4 = "---";
                    $res->ipv6  = "---";
                    $res->onion = "---";
                }
            } catch (Exception $ex) {
                $res->total = "---";
                $res->enabled = "---";
                $res->stable = "---";
                $res->inqueue = "---";
                $res->ipv4 = "---";
                $res->ipv6 = "---";
                $res->onion = "---";
            }   
        }
        return $res;
    }
    function ui_getMasternodeStatus($address = "", $ignore_cache = true){
        global $settings;
        $res = array();
        $cache_timeout = 290; // seconds
        $load_from_daemon = false;
        if (!empty($address)) {$ignore_cache = true;}
        if (!$ignore_cache) {
            // load from cache
            $cache = db_getMasternodeCache(time()-$cache_timeout);
            if (count($cache)<1){
                $load_from_daemon = true;
            } else {
                // proceed with cache
                $cache = $cache[0];
                if (isset($cache->list)){
                    foreach($cache->list as $mn){
                        $res[$mn->txhash."-".$mn->outidx] = $mn;
                    }
                } else {
                    $load_from_daemon = true;
                }
            }
        } else {
            $load_from_daemon = true;
        }

        // LOAD FROM DAEMON
        if ($load_from_daemon){
            try {
                if ($settings["list_masternodes_method"] == 'listmasternodes'){
                    $info = rpc_listmasternodes($address);
                    //var_dump($info);
                    if (count($info) > 0) {
                        foreach($info as $mnr){
                            $mn = new stdClass();

                            // "rank": 10,
                            $mn->rank = (isset($mnr->rank)) ? $mnr->rank : -1;
                            // "network": "ipv4",
                            $mn->network = $mnr->network;
                            // "txhash": "4e2393cd56e933c1829de994f5c3f5ae4e946a071ac0e6557cbc4d03b9e069d8",
                            $mn->txhash = $mnr->txhash;
                            // "outidx": 0,
                            $mn->outidx = $mnr->outidx;
                            // "status": "ENABLED",
                            $mn->status = $mnr->status;
                            // "addr": "<address>",
                            $mn->addr = $mnr->addr;
                            // "version": 70914,
                            $mn->version = $mnr->version;
                            // "lastseen": 1550050582,
                            $mn->lastseen = $mnr->lastseen;
                            // "activetime": 1094968,
                            $mn->activetime = $mnr->activetime;
                            // "tier": 1
                            if (isset($mnr->tier)) {$mn->tier = $mnr->tier;}
                            // "lastpaid": 1550050204
                            $mn->lastpaid = $mnr->lastpaid;
                            $res[$mn->txhash."-".$mn->outidx] = $mn;
                        }
                    }
                } else if ($settings["list_masternodes_method"] == 'masternode_list'){ //STD
                    $info = rpc_masternodelist($address);
                    //var_dump($info);
                    if (count($info) > 0) {
                        foreach($info as $mnr){
                            $mn = new stdClass();

                            // "rank": 10,
                            $mn->rank = $mnr->rank;
                            // "network": "ipv4",
                            $mn->network = $mnr->network;
                            // "txhash": "4e2393cd56e933c1829de994f5c3f5ae4e946a071ac0e6557cbc4d03b9e069d8",
                            $mn->txhash = $mnr->txhash;
                            // "outidx": 0,
                            $mn->outidx = $mnr->outidx;
                            // "status": "ENABLED",
                            $mn->status = $mnr->status;
                            // "addr": "<address>",
                            $mn->addr = $mnr->addr;
                            // "version": 70914,
                            $mn->version = $mnr->version;
                            // "lastseen": 1550050582,
                            $mn->lastseen = $mnr->lastseen;
                            // "activetime": 1094968,
                            $mn->activetime = $mnr->activetime;
                            // "lastpaid": 1550050204
                            $mn->lastpaid = $mnr->lastpaid;
                            $res[$mn->txhash."-".$mn->outidx] = $mn;
                        }
                    }
                } else if ($settings["list_masternodes_method"] == 'masternodelist') { //DIP2
                    $info = (array)rpc_masternodelist($address);
                    //var_dump($info);
                    if (count($info) > 0) {
                        foreach($info as $key=>$mnr){
                            $mn = new stdClass();

                            $ks = explode("-",$key);
                            // "rank": 10,
                            $mn->rank = "N/A";
                            // "network": "ipv4",
                            $mn->network = "ipv".getIpEndpointInfo($mnr->address)->version;;
                            // "txhash": "4e2393cd56e933c1829de994f5c3f5ae4e946a071ac0e6557cbc4d03b9e069d8",
                            $mn->txhash = $ks[0];
                            // "outidx": 0,
                            $mn->outidx = $ks[1];
                            // "status": "ENABLED",
                            $mn->status = $mnr->status;
                            // "addr": "<address>",
                            $mn->addr = $mnr->payee;
                            // "version": 70914,
                            $mn->version = "N/A";
                            // "lastseen": 1550050582,
                            $mn->lastseen = $mnr->lastpaidtime;
                            // "activetime": 1094968,
                            $mn->activetime = "N/A";
                            // "lastpaid": 1550050204
                            $mn->lastpaidtime = $mnr->lastpaidtime;
                            $mn->lastpaidblock = $mnr->lastpaidblock;
                            $mn->owneraddr = $mnr->owneraddress;
                            $mn->votingaddr = $mnr->votingaddress;
                            $mn->colladdr = $mnr->collateraladdress;
                            $mn->pubkeyoperator = $mnr->pubkeyoperator;

                            if (isset($mnr->type) && $mnr->type!="" && strtolower($mnr->type)!="regular") {
                                $mn->tier = $mnr->type;
                            }

                            $res[$key] = $mn;
                        }
                    }
                } else if ($settings["list_masternodes_method"] == 'smartnode_list_json') { //DIP2
                    $info = (array)rpc_smartnode_list_json($address);
                    //var_dump($info);
                    if (count($info) > 0) {
                        foreach($info as $key=>$mnr){
                            $mn = new stdClass();

                            $ks = explode("-",$key);
                            // "rank": 10,
                            $mn->rank = "N/A";
                            // "network": "ipv4",
                            $mn->network = "ipv".getIpEndpointInfo($mnr->address)->version;;
                            // "txhash": "4e2393cd56e933c1829de994f5c3f5ae4e946a071ac0e6557cbc4d03b9e069d8",
                            $mn->txhash = $ks[0];
                            // "outidx": 0,
                            $mn->outidx = $ks[1];
                            // "status": "ENABLED",
                            $mn->status = $mnr->status;
                            // "addr": "<address>",
                            $mn->addr = $mnr->payee;
                            // "version": 70914,
                            $mn->version = "N/A";
                            // "lastseen": 1550050582,
                            $mn->lastseen = $mnr->lastpaidtime;
                            // "activetime": 1094968,
                            $mn->activetime = "N/A";
                            // "lastpaid": 1550050204
                            $mn->lastpaidtime = ($mnr->lastpaidtime == 0) ? null : $mnr->lastpaidtime;
                            $mn->lastpaidblock = ($mnr->lastpaidblock == 0) ? null: $mnr->lastpaidtime;
                            $mn->owneraddr = $mnr->owneraddress;
                            $mn->votingaddr = $mnr->votingaddress;
                            $mn->colladdr = $mnr->collateraladdress;
                            $res[$key] = $mn;
                        }
                    }
                
                } else if ($settings["list_masternodes_method"] == 'masternode_list_full') { //PHC
                    $info = rpc_masternodelistfull($address);
                    if (isset($settings["list_masternodes_columnmap"])){
                        $cmap = $settings["list_masternodes_columnmap"];
                    } else {
                        $cmap = [
                            "status"        => 0,
                            "version"       => 1,
                            "addr"          => 2,
                            "lastpaid"      => 4,
                            "activetime"    => 5,
                            "lastseen"      => 6,

                        ];
                    }
                    foreach($info as $key=>$data){
                        $mn = new stdClass();
                        $ka = preg_split('/-/', $key,-1,PREG_SPLIT_NO_EMPTY);
                        $da = preg_split('/\s+/', $data,-1,PREG_SPLIT_NO_EMPTY);
                        $mn->rank = "N/A";
                        $mn->network = "ipv".getIpEndpointInfo($da[3])->version;
                        $mn->txhash     = $ka[0];
                        $mn->outidx     = $ka[1];
                        $mn->status     = $da[$cmap["status"]];
                        $mn->addr       = $da[$cmap["addr"]];
                        $mn->version    = $da[$cmap["version"]];
                        $mn->lastseen   = $da[$cmap["lastseen"]];
                        $mn->activetime = $da[$cmap["activetime"]];
                        $mn->lastpaid   = $da[$cmap["lastpaid"]];

                        $mn->lastseen = max($mn->lastseen, $mn->lastpaid);
                        $res[$mn->txhash."-".$mn->outidx] = $mn;

                    }
                } else if ($settings["list_masternodes_method"] == 'masternode_list-details') { //Nexalt
                    $info = rpc_masternodelistdetails($address);
                    $mdp = "masternode-details";
                    if (isset($info) && isset($info->$mdp)){
                        $md = $info->$mdp;
                        if (is_array($md)){
                            foreach ($md as $m){
                                $mn = new stdClass();
                                $mn->rank       = (isset($m->rank)) ? $m->rank: "N/A";
                                $mn->txhash     = (isset($m->vin)) ? $m->vin : "N/A" ;
                                $mn->outidx     = (isset($m->outidx)) ? $m->outidx : "?" ;
                                $mn->status     = "UNKNOWN";
                                if (isset($m->status)){
                                    switch ($m->status) {
                                        case 0:
                                            $mn->status = "EXPIRED";
                                            break;
                                        case 1:
                                            $mn->status = "ENABLED";
                                            break;
                                        default:
                                        $mn->status     = "UNKNOWN";
                                    }
                                }
                                $mn->addr       = (isset($m->pubkey)) ? $m->pubkey : "N/A" ;
                                $mn->version    = (isset($m->protocol)) ? $m->protocol : "N/A" ;
                                $mn->lastseen   = (isset($m->lastseen)) ? $m->lastseen : "N/A" ;
                                $mn->activetime = (isset($m->activeseconds)) ? $m->activeseconds : "N/A" ;
                                $mn->ip_addr    = (isset($m->address)) ? $m->address : "N/A" ;
                                $mn->network = (isset($m->address)) ? "ipv".getIpEndpointInfo($m->address)->version : "N/A";

                                if (!empty($address) && $mn->addr == $address){
                                    $res[$mn->txhash."-".$mn->outidx] = $mn;
                                } else if (empty($address)) {
                                    $res[$mn->txhash."-".$mn->outidx] = $mn; 
                                }
                                
                            }
                        }

                    }

                }
            } catch (Exception $e) {
                //$res->status = "OFFLINE";
                //$res->version = "not available";
                //$res->protocolversion = "not available";
                //$res->connections = "not available";
            }
        }
        return $res;
    }
    function getMasternodeList(){
        $mns = ui_getMasternodeStatus(""); 
        $result = array();
        foreach($mns as $key => $mn){
            $m = array();
            $tier_str = "";
            if (isset($mn->tier)) {
                $tier_str = "<span class='badge badge-info ml-2 upper'><i class='fab fa-hubspot'></i>&nbsp;".$mn->tier."</span>";
            }            
            if (in_array($mn->status,["ENABLED"])) {
            $badge_class="success";
            } else if (in_array($mn->status,["ACTIVE", "PRE-ENABLED", "WATCHDOG_EXPIRED"])) {
            $badge_class="warning";
            } else {
            $badge_class="danger";
            }
            array_push($m,"<a class='mnlist-address primary-text' href='../address/?address=$mn->addr'>$mn->addr</a>".$tier_str);
            array_push($m,"<h6><span class='mnlist-status badge badge-$badge_class'>$mn->status</span></h6>");
            array_push($m,"<span class='mnlist-version '>$mn->version</span>");
            array_push($m,"<span class='mnlist-lastseen'>".date('Y-m-d H:i:s', $mn->lastseen)."</span>");
            array_push($m,"<span class='mnlist-activetime'>".timediffToParts($mn->activetime)->string."</span>");
            array_push($result, $m);
        }
        //return json_encode($result);
        $rstr = json_encode($result);
        $res = strtr($rstr,"{}","[]");
        return $res;
    }
    function getMnSyncStatus(){
        $res = false;
        try {
            $mns = rpc_mnsyncstatus();
            if (isset($mns->IsMasternodeListSynced)) {
                $res = $mns->IsMasternodeListSynced;
            } else if(isset($mns->IsSynced)){
                $res = $mns->IsSynced;
            } else if (isset( $mns->RequestedMasternodeAssets)){
                if ($mns->RequestedMasternodeAssets >=998) { $res =true; } else { $res = false; }
            } else if (is_null($mns)){
                $res=null;
            }
        } catch (Exception $ex) {
            $res = null;
        }
        return $res;
    }
    function getBlockchainSyncStatus(){
        global $settings;
        $res = false;
        if ($settings["getchainsync_method"] == "getblockchaininfo"){
            $bcs = rpc_getblockchaininfo();
            if (!is_null($bcs)){
                if (isset($bcs->blocks) && isset($bcs->headers)){
                    if ($bcs->blocks > 0 && ((int)$bcs->headers - (int)$bcs->blocks) < (int)$settings["maturity"]){
                        return true;
                    } else {
                        return false;
                    }
                } else {
                    return true;
                }
            } else {
                return false;
            }
        }  else if ($settings["getchainsync_method"] == "mnsync"){
            try {
                $bcs = rpc_mnsyncstatus();
                if (!is_null($bcs)) {
                    if (isset($bcs->IsBlockchainSynced)){
                        $res = $bcs->IsBlockchainSynced;
                    } else {
                        $res = true;
                    }
                } else {
                    return false;
                }

            } catch (Exception $ex) {
                $res = false;
            }
            return $res;
        } else {
            return true;
        }
    }
    /* Scales a raw figure onto an SI prefix, so 243108977.6 reads as 243.109 M.
     *
     * getNetworkHashrate() and getDifficulty() each carried their own copy of
     * this ladder. Two copies was already one more than the thing needs; adding
     * a per-algorithm figure to each would have made it four, and four copies
     * of a rounding rule drift apart. The thresholds, the division and the
     * three decimal places are lifted unchanged from those copies, so every
     * figure scales exactly as it did before.
     *
     * Returns {value, dimension}; dimension is "" below 1000. */
    function ui_ScaleSi($n){
        $res = new stdClass();
        $units = array(
            array(1000000000000000000000000, "Y"),
            array(1000000000000000000000,    "Z"),
            array(1000000000000000000,       "E"),
            array(1000000000000000,          "P"),
            array(1000000000000,             "T"),
            array(1000000000,                "G"),
            array(1000000,                   "M"),
            array(1000,                      "k"),
        );
        foreach ($units as $unit){
            if ($n >= $unit[0]){
                $res->value = dflt(cdec($n)/$unit[0],3);
                $res->dimension = $unit[1];
                return $res;
            }
        }
        $res->value = dflt(cdec($n),3);
        $res->dimension = "";
        return $res;
    }

    /* Hashrate and difficulty per proof-of-work algorithm, for a chain that
     * mines with more than one of them.
     *
     * getnetworkhashps and getdifficulty each answer for ONE algorithm -- the
     * one the daemon's -powalgo names, which on Avian defaults to x16rt. On a
     * dual-algorithm chain that makes both of them a figure for half the
     * network presented as the whole of it, and nothing on the page says which
     * half. getmininginfo answers with every algorithm at once:
     *
     *   networkhashps, difficulty                     -- the -powalgo default
     *   networkhashps_<algo>, difficulty_<algo>       -- one pair per algorithm
     *
     * The suffix is the daemon's own lowercase name for the algorithm, which is
     * strtolower() of the name the operator already listed in
     * settings["pow_algos"] -- Avian's POW_TYPE_NAMES are "x16rt" and
     * "minotaurx" against configured "X16RT" and "MinotaurX". So the keys are
     * derived from configuration that already exists and there is nothing new
     * to set up.
     *
     * Returns null, and every caller then behaves exactly as it did before,
     * when the chain names fewer than two algorithms for right now, when the
     * daemon cannot be reached, or when any one of the expected keys is absent
     * -- which is what a single-algorithm daemon and a dual-algorithm daemon
     * before its fork both look like. Missing one algorithm is the whole answer
     * going missing rather than one row of it: a split that quietly drops a
     * side still reads as a complete picture, and would be a worse lie than the
     * single figure it replaced.
     *
     * Memoised for the request. Both getNetworkHashrate() and getDifficulty()
     * want it, and the page draws them side by side; one round trip now serves
     * four figures where the chain used to spend two on two. */
    function ui_GetAlgoMiningInfo(){
        static $asked = false;
        static $value = null;
        if ($asked) { return $value; }
        $asked = true;
        $value = ui_ReadAlgoMiningInfo();
        return $value;
    }

    /* The CHAINMETRICS field-name suffix for an algorithm: hashrate_x16rt,
     * difficulty_minotaurx and so on.
     *
     * The daemon's own lowercase name, with anything that is not a letter, a
     * digit or an underscore replaced. An algorithm name is operator input, and
     * to MongoDB a field name containing a dot is a path into a nested document
     * rather than a name -- so a chain whose operator wrote "X16R.v2" would
     * otherwise write a field nobody could read back. One function because the
     * sampler and the aggregation have to agree on the spelling exactly. */
    function ui_AlgoMetricKey($name){
        return preg_replace('/[^a-z0-9_]/', '_', strtolower(trim((string)$name)));
    }

    /* The reading itself, with no memo in front of it.
     *
     * A page wants one reading for the whole request and gets it through
     * ui_GetAlgoMiningInfo(). A sampler wants a reading at the moment it asks,
     * and a memo is the wrong thing to put in front of a sampler even where it
     * would happen to be harmless -- the metrics loader runs once per
     * invocation today, but a cached figure written to a time series as though
     * it were measured now is the kind of fault that is invisible until the
     * series is used to answer a question. */
    function ui_ReadAlgoMiningInfo(){
        global $settings;
        $value = null;

        $names = ui_GetPowAlgoNames();
        if (count($names) < 2) { return $value; }

        try {
            $mi = rpc_getmininginfo();
        } catch (Exception $ex) {
            return $value;
        }
        if (!is_object($mi)) { return $value; }

        /* gethashps_multiplier scales what the daemon reports, so it has to
           scale the per-algorithm figures too -- otherwise the parts would not
           add up to anything like the whole on a chain that needs it. */
        $mult = isset($settings["gethashps_multiplier"]) ? $settings["gethashps_multiplier"] : 1;
        $rows = array();
        foreach ($names as $name){
            $hkey = "networkhashps_".strtolower((string)$name);
            $dkey = "difficulty_".strtolower((string)$name);
            if (!isset($mi->$hkey) || !isset($mi->$dkey)) { return $value; }
            $row = new stdClass();
            $row->name = (string)$name;
            $row->hashrate = $mi->$hkey * $mult;
            $row->difficulty = $mi->$dkey;
            array_push($rows, $row);
        }

        $res = new stdClass();
        $res->algorithms = $rows;

        /* Which algorithm the daemon's own unlabelled figures belong to -- the
           -powalgo default -- decided on difficulty, never on hashrate.

           getmininginfo's "difficulty" is GetDifficulty(powType): a direct read
           of the chainstate for one algorithm, with no window and no smoothing,
           so it equals that algorithm's difficulty_<name> exactly, bit for bit,
           on every build that reports both.

           Its "networkhashps" cannot do this job, though it looks as if it can.
           It is an estimate over a short window, and how that window is walked
           differs between daemon builds: on Avian 0.5.0.6 the headline comes
           back about 11% under networkhashps_x16rt on a node whose -powalgo IS
           x16rt, because the walk is not filtered by algorithm and so divides
           one algorithm's work by a span containing the other's blocks. Matching
           on it therefore named no algorithm at all, and the default algorithm's
           chart inherited nothing and drew empty. A figure that happens to be
           equal on the build you read the source of is not an identifier.

           If two algorithms report the identical difficulty the match says
           nothing, because then it genuinely cannot tell which one it is. */
        $res->default_algorithm = null;
        if (isset($mi->difficulty)){
            $matched = array();
            foreach ($rows as $row){
                if ((float)$row->difficulty === (float)$mi->difficulty) { array_push($matched, $row->name); }
            }
            if (count($matched) == 1) { $res->default_algorithm = $matched[0]; }
        }

        $value = $res;
        return $value;
    }

    /* Copies the per-algorithm rows of a getNetworkHashrate() or getDifficulty()
     * result onto a cache entry, split into whole and fraction the same way the
     * headline figure is, so a template renders a row exactly as it renders the
     * big number above it.
     *
     * Does nothing at all on a single-algorithm chain, so the cache built there
     * holds the same keys it held before. A cache written by an older version
     * simply has no rows, and every template tests for them before drawing. */
    function ui_CacheAlgoRows($entry, $figure){
        if (!isset($figure->algorithms)) { return; }
        $entry->algorithm = $figure->algorithm;
        $entry->algorithms = array();
        foreach ($figure->algorithms as $a){
            $row = new stdClass();
            $row->name = $a->name;
            $row->value = splitFloat($a->value,3,3);
            $row->dimension = $a->dimension;
            array_push($entry->algorithms, $row);
        }
    }

    /* The per-algorithm rows of a hashrate or difficulty cache entry, stacked,
     * to stand where the single big number stands on a one-algorithm chain.
     * Returns "" when the entry has no rows, and the caller then draws exactly
     * what it drew before.
     *
     * Each row wears the badge colour its algorithm wears in the blocks list
     * and in the 24-hour split, so the three places on the site that name an
     * algorithm name it the same way.
     *
     * $id_prefix gives the value and dimension spans stable ids -- hrAlgo0Text,
     * hrAlgo0Dim, hrAlgo1Text and so on -- because the overview page refreshes
     * its tiles in place. Without ids the rows would show the figures the page
     * was built with and then quietly stop moving, which is worse than a figure
     * that is merely stale: it looks live. */
    function ui_AlgoFigureRows($entry, $id_prefix, $unit = "", $grey = false){
        if (!isset($entry->algorithms) || count($entry->algorithms) == 0) { return ""; }
        $grey_cls = $grey ? " grey-text" : "";
        $out = "";
        $ix = 0;
        foreach ($entry->algorithms as $row){
            $name = htmlspecialchars((string)$row->name, ENT_QUOTES, "UTF-8");
            $cls  = ui_GetPowAlgoBadgeClass((string)$row->name);
            $out .= "<div class='d-flex justify-content-end align-items-baseline algo-figure'>"
                 .  "<span class='badge ".$cls." mr-2'>".$name."</span>"
                 .  "<span id='".$id_prefix.$ix."Text' class='h4-responsive font-weight-bold".$grey_cls."'>"
                 .  htmlspecialchars((string)$row->value->whole, ENT_QUOTES, "UTF-8")
                 .  ".<small>".htmlspecialchars((string)$row->value->fraction, ENT_QUOTES, "UTF-8")."</small>"
                 .  "</span>"
                 .  "<span class='font-small primary-text ml-1'><span id='".$id_prefix.$ix."Dim'>"
                 .  htmlspecialchars((string)$row->dimension, ENT_QUOTES, "UTF-8")."</span>".$unit."</span>"
                 .  "</div>";
            $ix++;
        }
        return $out;
    }

    /* The same rows laid out along one line, for the places that carry a figure
     * as a caption rather than as the subject of a card -- the difficulty line
     * under the overview's hashrate card, where a stack would push the card out
     * of step with the three beside it. Same ids, same badges, same "" when
     * there is nothing to show. */
    function ui_AlgoFigureInline($entry, $id_prefix, $unit = "", $grey = false){
        if (!isset($entry->algorithms) || count($entry->algorithms) == 0) { return ""; }
        $grey_cls = $grey ? "grey-text" : "dark-grey-text";
        $out = "";
        $ix = 0;
        foreach ($entry->algorithms as $row){
            $name = htmlspecialchars((string)$row->name, ENT_QUOTES, "UTF-8");
            $cls  = ui_GetPowAlgoBadgeClass((string)$row->name);
            $out .= "<span class='text-nowrap ml-2 algo-figure-inline'>"
                 .  "<span class='badge ".$cls." mr-1'>".$name."</span>"
                 .  "<span id='".$id_prefix.$ix."Text' class='font-small font-up h6-responsive font-weight-bold ".$grey_cls."'>"
                 .  htmlspecialchars((string)$row->value->whole, ENT_QUOTES, "UTF-8")
                 .  ".".htmlspecialchars((string)$row->value->fraction, ENT_QUOTES, "UTF-8")
                 /* The dimension sits in the text rather than in a span of its
                    own, exactly as the single-figure caption it replaces does.
                    A nested span would not survive the refresh: the script
                    rewrites the outer element's contents, which would take the
                    inner one with it and leave the unit missing from then on. */
                 .  htmlspecialchars((string)$row->dimension, ENT_QUOTES, "UTF-8").$unit
                 .  "</span></span>";
            $ix++;
        }
        return $out;
    }

    /* The per-algorithm rows as the overview's refresh sends them: the same
     * whole/fraction/dim triple the headline figure is sent as, in the order
     * ui_AlgoFigureRows() drew them, so the browser can write row i back into
     * the ids that renderer gave row i. Empty array when there are no rows, and
     * the script then leaves the tile alone. */
    function ui_AlgoRefreshRows($figure){
        $out = array();
        if (!isset($figure->algorithms)) { return $out; }
        foreach ($figure->algorithms as $a){
            $split = splitFloat($a->value,3,3);
            array_push($out, array(
                "whole"    => $split->whole,
                "fraction" => $split->fraction,
                "dim"      => $a->dimension));
        }
        return $out;
    }

    function getNetworkHashrate(){
        $res = new stdClass();
        try{
            $algo = ui_GetAlgoMiningInfo();
            /* The headline figure is getnetworkhashps, exactly as it always
               was. getmininginfo reports a "networkhashps" too, and reading it
               here would save a round trip, but on some daemon builds it is a
               different estimator over a differently-walked window -- so taking
               it would quietly change what this number means, and what the
               metrics series built from it means, in an upgrade that claimed
               only to add per-algorithm figures beside it. The extra round trip
               is the price of the figure not moving under the reader. */
            $nhr = rpc_getnetworkhashps();
            $si = ui_ScaleSi($nhr);
            $res->hashrate = $nhr;
            $res->value = $si->value;
            $res->dimension = $si->dimension;
            if (!is_null($algo)){
                /* Only ever set on a multi-algorithm chain, so every caller
                   that does not know about algorithms sees exactly the object
                   it saw before. */
                $res->algorithm = $algo->default_algorithm;
                $res->algorithms = array();
                foreach ($algo->algorithms as $row){
                    $asi = ui_ScaleSi($row->hashrate);
                    $a = new stdClass();
                    $a->name = $row->name;
                    $a->hashrate = $row->hashrate;
                    $a->value = $asi->value;
                    $a->dimension = $asi->dimension;
                    array_push($res->algorithms, $a);
                }
            }
        } catch (Exception $ex) {
            $res->hashrate = "---";
            $res->value = "err";
            $res->dimension = "";
        }
        return $res;
    }
    function getDifficulty(){
        $res = new stdClass();
        try{
            $algo = ui_GetAlgoMiningInfo();
            /* getdifficulty, for the same reason getNetworkHashrate above keeps
               getnetworkhashps: the headline figure is not the place to change
               an estimator. */
            $nd = rpc_getdifficulty();
            $si = ui_ScaleSi($nd);
            $res->difficulty = $nd;
            $res->value = $si->value;
            $res->dimension = $si->dimension;
            if (!is_null($algo)){
                $res->algorithm = $algo->default_algorithm;
                $res->algorithms = array();
                foreach ($algo->algorithms as $row){
                    $asi = ui_ScaleSi($row->difficulty);
                    $a = new stdClass();
                    $a->name = $row->name;
                    $a->difficulty = $row->difficulty;
                    $a->value = $asi->value;
                    $a->dimension = $asi->dimension;
                    array_push($res->algorithms, $a);
                }
            }
        } catch (Exception $ex) {
            $res->difficulty = "---";
            $res->value = "err";
            $res->dimension = "";
        }
        return $res;
    }
    function getRpcBlockCount(){
        $res = -1;
        try {
            $res = rpc_getblockcount();
        } catch (Exception $ex) {
            $res = -1;
        }
        return $res;
    }
    function getPeersInfo(){
        global $settings;
        /* Default closed: an operator who has never heard of this key gets the
           private peers hidden, which is the safe way round. Set it true only on
           a deployment whose whole network is private -- a regtest or lab chain
           -- where filtering would otherwise empty the page. */
        $show_private = (isset($settings["show_private_peers"]) && $settings["show_private_peers"]);
        $res = new stdClass();
        $res->outbound = array();
        $res->inbound  = array();
        $res->ipv6count = 0;
        $res->ipv4count = 0;
        $res->privatecount = 0;
        $res->protocols = array();
        $res->clients = array();
        try {
            $r = rpc_getpeerinfo();
        } catch (Exception $e) {
            return $res;
        }
        if (count($r)>0){
            foreach($r as $info){
                $peer = new stdClass();
                $info = (array) $info;
                if (isset($info['addr']))           {
                    $ipe = getIpEndpointInfo($info['addr']);
                    $peer->ip          = $ipe->ip;
                    $peer->port        = $ipe->port;
                    $peer->ipver       = $ipe->version;
                } 
                else {
                    $peer->ip         = null;
                    $peer->port       = null;
                    $peer->ipver      = null;
                }
                if (isset($info['version']))        {$peer->protocol    = (int)$info['version'];}           else {$peer->protocol   = null;}
                if (isset($info['subver']))         {$peer->client      = trim((string)$info['subver'],'/');}         else {$peer->client     = null;}
                if (isset($info['pingtime']))       {$peer->pingtime    = (float)$info['pingtime'];}        else {$peer->pingtime   = null;}
                if (isset($info['synced_blocks']))  {$peer->blocks      = (int)$info['synced_blocks'];}     else {$peer->blocks     = null;}
                if (isset($info['synced_headers'])) {$peer->headers     = (int)$info['synced_headers'];}    else {$peer->headers    = null;}
                if (isset($info['inbound']))        {$peer->inbound     = (bool)$info['inbound'];}          else {$peer->inbound    = null;}
        
                if (!empty($peer->ip) && !$show_private && !ui_isPublicPeerAddress($peer->ip)){
                    /* Dropped before it reaches any count, chart, table or the
                       addnode list -- all of those are rendered on a public page.
                       Counted here only so the operator can account for the
                       difference against the daemon's own getconnectioncount. */
                    $res->privatecount += 1;
                    continue;
                }
                if (!empty($peer->ip)){
                    $peer->ipver == 6 ? $res->ipv6count += 1 : $res->ipv4count += 1;
                    if ($peer->inbound){
                        array_push($res->inbound, $peer);
                    } else {
                        array_push($res->outbound, $peer);
                    }
                    if (array_key_exists($peer->protocol,$res->protocols)){
                        $res->protocols[$peer->protocol] +=1;
                    } else {
                        $res->protocols[$peer->protocol] = 1;
                    }
                    if (array_key_exists($peer->client,$res->clients)){
                        $res->clients[$peer->client] +=1;
                    } else {
                        $res->clients[$peer->client] = 1;
                    }

                }
            }
        }
        //var_dump($res);
        asort($res->protocols);
        asort($res->clients);
        return $res;
    }
    function getBlockHash($block_ix){
        $res = '';
        try {
            $res = rpc_getblockhash($block_ix);
        } catch (Exception $e){
        }
        return $res;
    }
  // MongoDB Requests
    function getTimeSinceLastExplorerBlock(){
        global $dbm;
        global $settings;

        $res = new stdClass();
        $last_block = db_getLastBlocks(1);
        if (count($last_block) > 0){
            (int)$tdif = (time() - $last_block[0]->block_time_sec);
            if ($tdif < 0) {$tdif=0;}
            $res = timediffToParts($tdif);

        } else {
            (int)$res->days =-1;
            (int)$res->hours=-1;
            (int)$res->minutes=-1;
            (int)$res->seconds =-1;
            (int)$res->diff = -1;
            $res->string = "---";
        }
        
        return $res;
    }    
    function getTimeSinceLastDaemonBlock(){
        global $dbm;
        global $settings;

        $res = new stdClass();
        $lbi = rpc_getblockcount();
        $lbh = rpc_getblockhash($lbi);
        $block_data = rpc_getblock($lbh);

        $block_time = isset($block_data->time) ? $block_data->time : null ;
        if (!is_null($block_time)){
            (int)$tdif = (time() - $block_time);
            if ($tdif < 0) {$tdif=0;}
            $res = timediffToParts($tdif);

        } else {
            (int)$res->days =-1;
            (int)$res->hours=-1;
            (int)$res->minutes=-1;
            (int)$res->seconds =-1;
            (int)$res->diff = -1;
            $res->string = "---";
        }
        
        return $res;
    } 
    function getAverageBlockSpacing($period_minutes, $to_timestamp){
        $res = new stdClass();
        $from_timestamp = $to_timestamp - $period_minutes*60;
        $blocks = db_countBlocksByTimeRange($from_timestamp, $to_timestamp);
        if($blocks>0){
            $avg_bs = ($to_timestamp - $from_timestamp)/$blocks;
            $res->totalSeconds = $avg_bs;
            $res->minutes = floor($avg_bs/60);
            if ($res->minutes ==0){
                $res->seconds = dflt($avg_bs,1);
                $res->string=fpp($res->seconds,1)."s";
            } else {
                $res->seconds = floor($avg_bs - $res->minutes * 60);
                $res->string=$res->minutes."m ".str_pad($res->seconds,2,'0', STR_PAD_LEFT)."s";
            }
        } else {
            $res->minutes=-1;
            $res->seconds=-1;
            $res->totalSeconds=-1;
            $res->n = -1;
            $res->string = "---";
        }
        return $res;
    }
    function getBlockRewards($period_minutes, $to_timestamp){
        $res = new stdClass();
        $from_timestamp = $to_timestamp - $period_minutes*60;
        $ba = db_getBlockRewardSumByTimeRange($from_timestamp,$to_timestamp);
        if (count($ba)>0){
            $res->totalFee      = dflt($ba[0]->totalFee);
            $res->totalStake    = dflt($ba[0]->totalStake);
            $res->totalReward   = dflt($ba[0]->totalReward);
            $res->totalMn       = dflt($ba[0]->totalMn);
            $res->totalDev      = dflt($ba[0]->totalDev);
            $res->totalDev      = dflt($ba[0]->totalPow);
            $res->blockCount    = dflt($ba[0]->blockCount);
        } else {
            $res->totalFee      = 0;
            $res->totalStake    = 0;
            $res->totalReward   = 0;
            $res->totalMn       = 0;
            $res->totalDev      = 0;
            $res->totalPow      = 0;
            $res->blockCount    = 1;

        }
        return $res;
    }
    function uiGetDbCoinSupply(){
        global $settings;
        $res = new stdClass();
        $cbs = 0;
        $pcbs = 0;
        $burned = 0;
        try {
            $cbs = db_getAddressData("Coinbase")[0]->sent;
        } catch (Exception $e) {
        }
        try {
            $pcbs = db_getAddressData("PoS Coinbase")[0]->sent;
        } catch (Exception $e) {
        }
        try {
            if (isset($settings['burn_addreses']) && count($settings['burn_addresses'])>0){
                foreach ($settings['burn_addresses'] as $ba){
                    $bb = db_getAddressData($ba);
                    if (count($bb) > 0){
                        $burned += $bb[0]->balance;
                    }
                }
            } else {
                $burned = db_getAddressData("Fee Collector")[0]->received;
            }
            
        } catch (Exception $e) {
        }
        $ms = $cbs+$pcbs;
        ($ms != 0) ? $res->moneysupply = fpp($ms) : $res->moneysupply = "not available";
        $cc = $cbs+$pcbs-$burned;
        ($cc != 0) ? $res->coincirculation = fpp($cc) : $res->coincirculation = "not available";
        $res->burned = fpp($burned);
        try {
            $zc = db_getAddressData("Zerocoin")[0];
            !isset($zc) ? $res->zerocoinsupply = "not available" : $res->zerocoinsupply = fpp($zc->balance);
        } catch (Exception $e) {
            $res->zerocoinsupply = "not available";
        }
        return $res;
    }
    function getTopMovesWithinMinutes($number = 10, $minutes, $up_to  = -1){
        if ($up_to < 0) { $up_to = time(); }
        $res = db_getTopAddressMovesByTimeRange($up_to-($minutes*60), $up_to, $number ,false,true,true);
        return $res;
    }
    function getAddressMovesList($address, $limit = 0, $skip = 0){
        $result = array();

        if(!empty($address)) {
            $rpc_bc = getRpcBlockCount();
            $ams = db_getAddressMovesDataByAddress($address, $limit, $skip); 
            foreach($ams as $am) {
                $m = array();
                $conf = $rpc_bc - $am->block_ix;
                if($conf < 0){$conf="---";}
                if ($am->amount<0) {
                    $am_class="danger";
                  } else if ($am->amount>0) {
                    $am_class="success";
                  } else {
                    $am_class="muted";
                  }
                  $amount_split = splitFloat($am->amount,8,8);
                  array_push($m,"<span class='txlist-timestamp '>".date('Y-m-d H:i:s', $am->move_time_sec)."</span>");
                  array_push($m,"<a class='txlist-txid primary-text' href='../tx/?txid=".$am->tx_id."'>".$am->tx_id."</a>");
                  array_push($m,"<a class='txlist-conf' href='../block/?block=".$am->block_ix."'>" .$conf."</a>");
                  array_push($m,"<span class='txlist-amount text-".$am_class."'>".$amount_split->whole."<small>.".$amount_split->fraction."</small></span>");
                  array_push($result, $m);
            }
        }
    
        //return json_encode($result);
        $rstr = json_encode($result);
        $res = strtr($rstr,"{}","[]");
        return $res;
    }
    function getLatestMarketsData(){
        $markets = new stdClass();
        (int)$markets->timestamp = 0;
        $markets->max_price = @cdec(0);
        $markets->avg_price = @cdec(0);
        $markets->min_price = @cdec(-1);
        $markets->volume_base = @cdec(0);
        $markets->volume_coin = @cdec(0);
        $markets->percent_change = @cdec(0);
        $markets->avg_percent_change = @cdec(0);
        $markets->metrics = array();
        $markets->base_prices = array();
        $markets->base_changes = array();
        $price_num = @cdec(0);
        $avg_pcent_num = @cdec(0);
        /* max_price and min_price used to test $metric->base == 'BTC' literally,
           so on a chain whose only pair is a stablecoin neither ever updated:
           max_price stayed at 0 and the top-level percent_change with it. The
           test was always meant to be "priced in the currency this explorer
           reports in", which is what the configured base says. */
        $base_sym = marketBaseSymbol();


        $db_mm = db_getLastMarketsMetric();
        if (count($db_mm)>0){
          $mm = $db_mm[0];
          $markets->timestamp = $mm->_id;
          if (count($mm->metrics)>0){
            foreach($mm->metrics as $metric){
                if (@cdec($markets->min_price)== -1){ $markets->min_price = @cdec($metric->latest);}
                if (@cdec($metric->latest) > ($markets->max_price) && strtoupper((string)$metric->base) === $base_sym){
                    $markets->max_price = @cdec($metric->latest);
                    $markets->percent_change = @cdec($metric->percent_change);
                }
                if (!is_null($metric->quote_volume)&&@cdec($metric->quote_volume)!=0){
                    $avg_pcent_num += (@cdec($metric->percent_change)/100)*@cdec($metric->quote_volume);
                }
                if (@cdec($metric->latest) < ($markets->min_price) && strtoupper((string)$metric->base) === $base_sym){
                    $markets->min_price = @cdec($metric->latest);
                }
                if (!is_null($metric->latest) && !is_null($metric->base_volume)) {
                    $price_num = $price_num + @cdec($metric->latest) * @cdec($metric->base_volume);
                    $markets->volume_base = $markets->volume_base + @cdec($metric->base_volume);
                    if (!is_null($metric->quote_volume)){
                        $markets->volume_coin = $markets->volume_coin + @cdec($metric->quote_volume);
                    }
                }
                array_push($markets->metrics,$metric);
            }
            try {
                $markets->avg_price = $markets->volume_base > 0 ? $price_num/$markets->volume_base : $markets->max_price;
                $markets->avg_percent_change = $markets->volume_coin > 0 ? 100*$avg_pcent_num/$markets->volume_coin : $markets->percent_change ;
            } catch (Exception $e){
                $markets->avg_price = null;
                $markets->avg_percent_change = null;
            }
          }
          if (count((array)$mm->base_prices)>0){
              foreach ($mm->base_prices as $cur=>$bp) {
                $markets->base_prices[$cur] = @cdec($bp);
              }
            //$markets->base_prices = $mm->base_prices;
          }
          if (count((array)$mm->base_changes)>0){
              foreach ($mm->base_changes as $cur=>$bc){
                $markets->base_changes[$cur] = @cdec($bc);
              }
            //$markets->base_changes = $mm->base_changes;
          }
        }
        return $markets;
    }
    function getTimeSinceTimestamp($timestamp){
        //global $dbm;
        //global $settings;

        $res = new stdClass();
        //$last_block = db_getLastBlocks(1);
        if (!empty($timestamp)){
            (int)$tdif = (time() - $timestamp);
            if ($tdif < 0) {$tdif=0;}
            $res = timediffToParts($tdif);

        } else {
            (int)$res->days =-1;
            (int)$res->hours=-1;
            (int)$res->minutes=-1;
            (int)$res->seconds =-1;
            (int)$res->diff = -1;
            $res->string = "---";
        }
        
        return $res;
    } 
    function getChainMetricsAggregates($end_time, $hours){
        //global $settings;
        $res = new stdClass();
        $res->timestamps = array();
        $res->masternodecount = array();
        $res->masternodecountenabled = array();
        $res->hashrate = array();
        $res->difficulty = array();
        $res->algorithms = array();   // multi-algo chains only; empty everywhere else

        /* A chain mining with more than one algorithm gets a hashrate and a
           difficulty series per algorithm. The plain hashrate and difficulty
           series stay exactly as they were, because something other than the
           chart reads them, but on such a chain they are one algorithm's and
           the chart stops drawing them.

           "inherit" marks the algorithm those plain fields hold -- the daemon's
           -powalgo default. Its per-algorithm series inherits them for every
           hour sampled before the per-algorithm fields existed, so its history
           is whole from the first hour the explorer ever recorded rather than
           from today. That is not a convenience: those readings ARE that
           algorithm's and always were, which is the whole fault being fixed.

           When the default cannot be named -- the daemon is unreachable, or two
           algorithms report the identical hashrate -- nothing inherits, and the
           per-algorithm series then begin where sampling began. Guessing which
           one to credit with seven days of history would be worse: it would put
           one algorithm's work on another's chart. */
        $algo_spec = array();
        $algo_names = ui_GetPowAlgoNames();
        if (count($algo_names) > 1){
            $algo_info = ui_GetAlgoMiningInfo();
            $default_key = (!is_null($algo_info) && !is_null($algo_info->default_algorithm))
                ? ui_AlgoMetricKey($algo_info->default_algorithm) : null;
            foreach ($algo_names as $algo_name){
                $key = ui_AlgoMetricKey($algo_name);
                if ($key === "") { continue; }
                array_push($algo_spec, array("key" => $key, "inherit" => ($key === $default_key)));
                $row = new stdClass();
                $row->name = (string)$algo_name;
                $row->key  = $key;
                $row->inherited = ($key === $default_key);
                $row->hashrate = array();
                $row->difficulty = array();
                array_push($res->algorithms, $row);
            }
        }

        $stime = milliseconds();
        $mm = db_getChainMetricsHourlyAggregates($end_time, $hours, $algo_spec);
        $res->qtime = milliseconds()-$stime;
        $since_time = $end_time - $hours*3600 - ($end_time % 3600);

        for ($i=0; $i<$hours+1; $i++){
            $hour = $since_time + 3600*$i;
            $res->timestamps[$i] = date('M, d H:i',$hour);
            $res->masternodecount[$i] = NAN;
            $res->masternodecountenabled[$i] = NAN;
            $res->hashrate[$i] = NAN;
            $res->difficulty[$i] = NAN;
            foreach ($res->algorithms as $algo_row){
                $algo_row->hashrate[$i] = NAN;
                $algo_row->difficulty[$i] = NAN;
            }
        }
        foreach($mm as $m){
            $i = array_search($m->_id->toDateTime()->format('M, d H:i'), $res->timestamps);
            $res->masternodecount[$i] = floor($m->avgMasternodeCount);
            $res->masternodecountenabled[$i] = floor($m->avgMasternodeCountEnabled);
            $res->hashrate[$i] = ($m->avgHashrate);
            $res->difficulty[$i] = ($m->avgDifficulty);
            foreach ($res->algorithms as $algo_row){
                /* An hour in which this algorithm found nothing to sample is
                   left as NAN rather than written as zero. The chart spans
                   gaps, and a zero would draw a cliff to the axis that reads
                   as the algorithm having stopped. */
                $hkey = 'avgHashrate_'.$algo_row->key;
                $dkey = 'avgDifficulty_'.$algo_row->key;
                if (isset($m->$hkey) && !is_null($m->$hkey)) { $algo_row->hashrate[$i] = ($m->$hkey); }
                if (isset($m->$dkey) && !is_null($m->$dkey)) { $algo_row->difficulty[$i] = ($m->$dkey); }
            }
        }
        return $res;
    }
    function getChainMetricsAggregatesByHour($end_time, $hours){
        $res = new stdClass();
        $res->timestamps = array();
        $res->masternodecount = array();
        $res->masternodecountsum = array();
        $res->masternodecountn = array();
        $res->masternodecountenabled = array();
        $res->masternodecountenabledsum = array();
        $res->masternodecountenabledn = array();
        $res->hashrate = array();
        $res->hashratesum = array();
        $res->hashraten = array();
        $res->difficulty = array();
        $res->difficultysum = array();
        $res->difficultyn = array();
        $start_time = $end_time - $hours*3600 - ($end_time % 3600);
        $stime = milliseconds();
        $mm = db_getChainMetricsByTimeRange($start_time,$end_time);
        $res->qtime = milliseconds()-$stime;
        for ($i=0; $i<$hours+1; $i++){
            $hour = $start_time + 3600*$i;
            $res->timestamps[$i] = date('M, d H:i', $hour);
            $res->masternodecount[$i] = NAN;
            $res->masternodecountenabled[$i] = NAN;
            $res->hashrate[$i] = NAN;
            $res->difficulty[$i] = NAN;

            $res->masternodecountsum[$i] = null;
            $res->masternodecountenabledsum[$i] = null;
            $res->hashratesum[$i] = null;
            $res->difficultysum[$i] = null;

            $res->masternodecountn[$i] = 0;
            $res->masternodecountenabledn[$i] = 0; 
            $res->hashraten[$i] = 0; 
            $res->difficultyn[$i] = 0; 


        }
        foreach($mm as $m){
            $ts = $m->_id - ($m->_id % 3600);
            $i = array_search(date('M, d H:i',$ts), $res->timestamps);
            try {
                $res->masternodecountsum[$i] += $m->metrics->masternode_count->total;
                $res->masternodecountn[$i] += 1;
            } catch (Exception $e){}
            
            try {
                $res->masternodecountenabledsum[$i] += $m->metrics->masternode_count->enabled;  
                $res->masternodecountenabledn[$i] += 1;  
            } catch (Exception $e) {}

            try {
                $res->hashratesum[$i] += $m->metrics->hashrate;  
                $res->hashraten[$i] += 1;  
            } catch (Exception $e) {}
            
            try {
                $res->difficultysum[$i] += $m->metrics->difficulty;  
                $res->difficultyn[$i] += 1;  
            } catch (Exception $e) {}
        }
        for ($i=0; $i<$hours+1; $i++){
            if ($res->masternodecountsum[$i] != null){
                try{
                   $res->masternodecount[$i] = floor($res->masternodecountsum[$i]/$res->masternodecountn[$i]);
                } catch (Exception $e){}
            }
            if ($res->masternodecountsum[$i] != null){
                try{
                   $res->masternodecountenabled[$i] = floor($res->masternodecountenabledsum[$i]/$res->masternodecountenabledn[$i]);
                } catch (Exception $e){}
            }
            if ($res->hashratesum[$i] != null){
                try{
                   $res->hashrate[$i] = ($res->hashratesum[$i]/$res->hashraten[$i]);
                } catch (Exception $e){}
            }
            if ($res->difficultysum[$i] != null){
                try{
                   $res->difficulty[$i] = ($res->difficultysum[$i]/$res->difficultyn[$i]);
                } catch (Exception $e){}
            }
        }
        unset($res->masternodecountsum);
        unset($res->masternodecountn);
        unset($res->masternodecountenabledsum);
        unset($res->masternodecountenabledn);
        unset($res->hashratesum);
        unset($res->hashraten);
        unset($res->difficultysum);
        unset($res->difficultyn);

        return $res;
    }
    function getMarketPriceAggregatesByHour($end_time, $hours){
        $res = new stdClass();
        $res->timestamps = array();
        $res->markets = array();
        $res->vwap = array();
        $res->sum = array();
        $res->n = array();
        $start_time = $end_time - $hours*3600 - ($end_time % 3600);
        $stime = milliseconds();
        $mm = db_getMarketMetricsByTimeRange($start_time,$end_time);
        $res->qtime = milliseconds()-$stime;

        $vwap_sum = array();
        $vwap_n = array();
        for ($i=0; $i<$hours+1; $i++){
            $hour = $start_time + 3600*$i;
            $res->timestamps[$i] = date('M, d H:i', $hour);
        }
        $res->vwap = array_fill(0,$hours+1, NAN);
        $vwap_sum = array_fill(0,$hours+1, null);
        $vwap_n = array_fill(0,$hours+1, 0);
        foreach($mm as $m){
            $ts = $m->_id - ($m->_id % 3600);
            $i = array_search(date('M, d H:i',$ts), $res->timestamps);
            
            if (isset($m->vwap)){
                if (is_null($vwap_sum[$i])) { 
                    $vwap_sum[$i] = @cdec($m->vwap);
                    $vwap_n[$i] = 1; 
                } else {
                    $vwap_sum[$i] += @cdec($m->vwap);
                    $vwap_n[$i] += 1; 
                } 
            }

            foreach($m->metrics as $mx){
                if (!array_key_exists($mx->exchange,$res->markets)){
                    $res->markets[$mx->exchange] = array_fill(0,$hours+1, NAN);
                    $res->sum[$mx->exchange] = array_fill(0,$hours+1, null);
                    $res->n[$mx->exchange] = array_fill(0,$hours+1, 0);
                }
                if (is_null($res->sum[$mx->exchange][$i])){
                    $res->sum[$mx->exchange][$i] = @cdec($mx->latest);
                    $res->n[$mx->exchange][$i] += 1;
                } else {
                    if (!is_null(@cdec($mx->latest))) {
                        $res->sum[$mx->exchange][$i] = @cdec($res->sum[$mx->exchange][$i]) + @cdec($mx->latest);
                        $res->n[$mx->exchange][$i] += 1;
                    }
                }
            }
        }
        for ($i=0; $i<$hours+1; $i++){
            foreach ($res->markets as $exchange => $marray){
                if ($res->sum[$exchange][$i] != null){
                    $res->markets[$exchange][$i] = ($res->sum[$exchange][$i]/$res->n[$exchange][$i]);
                }
            }
            if (!is_null($vwap_sum[$i]) && $vwap_n[$i] != 0){
                $res->vwap[$i] = ($vwap_sum[$i]/$vwap_n[$i]);
            }
        }
        unset($res->sum);
        unset($res->n);
        return $res;
    }
    function ui_getCoinSupplyChartData(){
        global $settings;
        global $tt;
        $tt->createTimer("from_time",2);
        $from_time = db_getBlockByHeight(1)[0]->block_time_sec - (db_getBlockByHeight(1)[0]->block_time_sec % 3600);
        $tt->stopTimer("from_time");
        $tt->createTimer("to_time",2);
        $to_time = db_getBlockByHeight(db_getLastDbBlockNumber())[0]->block_time_sec;
        $tt->stopTimer("to_time");
        //echo "from {" . $from_time . "} => to {". $to_time . "}<br>";
        $tt->createTimer("db_getBlockRewardAggregatesDaily",2);
        $days = db_getBlockRewardAggregatesDaily($from_time, $to_time);
        $tt->stopTimer("db_getBlockRewardAggregatesDaily");
        //var_dump($days);
        $result = array();
        if (count($days)>0){
            for ($i=0; $i<count($days); $i++){
                $d = $days[$i];
                if (isset($settings['supply_chart_source']) && $settings['supply_chart_source'] == 'coincirculation'){
                    $result[$d->_id->toDateTime()->format('Y-m-d')] = dflt($d->coincirculation);
                } else {
                    $result[$d->_id->toDateTime()->format('Y-m-d')] = dflt($d->coinsupply);
                }
                
            }
        }
        return $result;
    }
    function ui_getAddressMovesChartData($address, $from_time, $to_time, $granularity_sec, $time_multiplier = 1000){
        $res = array();
        $data = db_getAddressMovesAggregatesByGranularity($address,$from_time,$to_time,$granularity_sec);
        if (count($data)>0){
            //create fer_timestamps
            $min_timestamp = $data[0]->_id - ($data[0]->_id % $granularity_sec);
            //$now = time();
            $max_timestamp = $to_time - ($to_time % $granularity_sec) + $granularity_sec; // $block_stats[count($block_stats)-1]->_id;
    
            // fill reference timestamps
            for ($ts = $min_timestamp; $ts <= $max_timestamp; $ts += $granularity_sec){
                $ts_ms = $ts*$time_multiplier;
                $res[$ts] = ["date" => $ts_ms];
                //$ref_timestamps[$ts_ms] = ["date" => date('Y-m-d', $ts)];
            }
            $bal = @cdec(0);
            foreach($data as $d){
                $ts = $d->_id;
                if (isset($d->movementsTotal)) {
                    $mov = @cdec($d->movementsTotal);
                    $res[$ts]["mov"] = $mov->toString();
                    $bal += $mov;
                    $res[$ts]["bal"] = ($bal > 0) ? $bal->toString() : 0;
                }
                if (isset($d->receivedTotal)) {
                    $recv = @cdec($d->receivedTotal);
                    $res[$ts]["recv"] = $recv->toString();
                }
                if (isset($d->sentTotal)) {
                    $sent = @cdec($d->sentTotal);
                    $res[$ts]["sent"] = (-$sent)->toString();
                }
            }
        }
        return $res;
    }
    /* The balance the address held when a bounded chart window opens, or null if
     * it cannot be established.
     *
     * The balance series is a running total. Starting it at zero is right only
     * while the series covers the whole history, which it did until the chart
     * began bounding its window: with a window it instead draws the *change*
     * since the window opened, and an address that has sent more than it received
     * inside the window draws a negative one, which the caller then clamps to a
     * flat, confident, wrong zero.
     *
     * Derived by working backwards from the stored balance rather than by summing
     * the movements before the window. Those are precisely the millions of
     * movements the window exists to avoid reading, whereas the net change across
     * the window is already in hand and the balance is one keyed lookup:
     *
     *     opening = balance_now - (net movement across the window)
     *
     * and since the window always ends at now, that is exact rather than an
     * approximation. Returns null rather than zero when there is no address
     * record, so the caller can omit the series instead of drawing a wrong one.
     */
    function ui_getChartOpeningBalance($address, $data){
        $ar = db_getAddressData($address);
        if (count($ar) == 0 || !isset($ar[0]->balance)) { return null; }
        $net = @cdec(0);
        foreach ($data as $d){
            if (isset($d->movementsTotal)) { $net = $net + @cdec($d->movementsTotal); }
        }
        return @cdec($ar[0]->balance) - $net;
    }

    function ui_getAddressMovesChartDataSip070($address, $from_time, $to_time, $granularity_sec, $time_multiplier = 1000, $time_limit_ms = 0){
        $res = array();
        /* The bucket arithmetic below takes a modulus by this and then steps a loop
           by it. At zero that is an uncaught DivisionByZeroError -- an Error rather
           than an Exception -- which is what "?gp=0" used to get out of this
           endpoint. Callers clamp, but the arithmetic is here, so refuse it here. */
        $granularity_sec = (int)$granularity_sec;
        if ($granularity_sec < 1) { $granularity_sec = 86400; }
        $data = db_getAddressMovesAggregatesByGranularity($address,$from_time,$to_time,$granularity_sec,true,$time_limit_ms);
        if (count($data)>0){
            //create fer_timestamps
            $min_timestamp = ($data[0]->_id - ($data[0]->_id % $granularity_sec));
            //$now = time();
            $max_timestamp = $to_time - ($to_time % $granularity_sec) + $granularity_sec; // $block_stats[count($block_stats)-1]->_id;
    
            $data_index = [];
            foreach($data as $ix=>$d){
                $data_index[$d->_id] = $ix;
            }

            /* A window that does not start at the beginning of the history has a
               balance behind it, and the series has to open from there. */
            $bal = @cdec(0);
            $show_bal = true;
            if ($from_time > 0){
                $opening = ui_getChartOpeningBalance($address, $data);
                if (is_null($opening)) { $show_bal = false; } else { $bal = $opening; }
            }
            // fill reference timestamps
            for ($ts = $min_timestamp; $ts <= $max_timestamp; $ts += $granularity_sec){
                $ts_ms = $ts*$time_multiplier;
                $res[$ts] = ["date" => $ts_ms];
                if (isset($data_index[$ts])) {
                    $d = $data[$data_index[$ts]];
                    if (isset($d->movementsTotal)) {
                        $mov = @cdec($d->movementsTotal);
                        $res[$ts]["mov"] = $mov->toString();
                        $bal += $mov;
                        if ($show_bal) { $res[$ts]["bal"] = ($bal > 0) ? $bal->toString() : 0; }
                    }
                    if (isset($d->receivedTotal)) {
                        $recv = @cdec($d->receivedTotal);
                        if ($recv > 0 ){
                            $res[$ts]["recv"] = $recv->toString();
                        }
                    }
                    if (isset($d->sentTotal)) {
                        $sent = @cdec($d->sentTotal);
                        if ($sent > 0) {
                            $res[$ts]["sent"] = (-$sent)->toString();
                        }
                    }
                } else {
                    if ($show_bal) { $res[$ts]["bal"] = ($bal > 0) ? $bal->toString() : 0; }
                }
                //$ref_timestamps[$ts_ms] = ["date" => date('Y-m-d', $ts)];
            }
        }
        return $res;
    }
    function ui_getAddressMovesChartDataSip032($address, $from_time, $to_time, $granularity_sec, $time_multiplier = 1000){ //SIP-032
        $res = array();

        // count moves
        $amc = db_getAddressMovesCountByAddress($address);

        if ($amc < 1000){
            // go standard
            return ui_getAddressMovesChartData($address, $from_time, $to_time, $granularity_sec, $time_multiplier);
        } else {
            // get starting date
            $fm = db_getAddressMovesDataWithFilter(['address'=>$address],1,0,['move_time_sec'=>1]);

            //$data = db_getAddressMovesAggregatesByGranularity($address,$from_time,$to_time,$granularity_sec);
            $bal = @cdec(0);
            //create fer_timestamps
            $min_timestamp = $fm[0]->move_time_sec - ($fm[0]->move_time_sec % $granularity_sec);
            $max_timestamp = $to_time - ($to_time % $granularity_sec);//$block_stats[count($block_stats)-1]->_id;
        
                // fill reference timestamps
            for ($ts = $min_timestamp; $ts <= $max_timestamp; $ts += $granularity_sec){
                $ts_ms = $ts*$time_multiplier;
                $res[$ts] = ["date" => $ts_ms];
                $te = $ts + $granularity_sec;
                $data = db_getAddressMovesAggregatesByGranularity($address,$ts,$te,$granularity_sec,false);
                if (count($data)>0){
                    $d = $data[0];
                    if (isset($d->movementsTotal)) {
                        $mov = @cdec($d->movementsTotal);
                        $res[$ts]["mov"] = $mov->toString();
                        $bal += $mov;
                        $res[$ts]["bal"] = ($bal > 0) ? $bal->toString() : 0;
                    }
                    if (isset($d->receivedTotal)) {
                        $recv = @cdec($d->receivedTotal);
                        $res[$ts]["recv"] = $recv->toString();
                    }
                    if (isset($d->sentTotal)) {
                        $sent = @cdec($d->sentTotal);
                        $res[$ts]["sent"] = (-$sent)->toString();
                    }
                }
            }
            return $res;
        }
    }

    function ui_validateChainStats($chain_stats, $granularity_sec){
        $valid = true;
        $block_stats = ui_calculateBlockStats($chain_stats->_id, $granularity_sec);
        //echo date("Y-m-d",$chain_stats->_id).": ";

        if (!is_null($block_stats) && isset($chain_stats->periods)){
            // compare the marker metrics between provided and calculated
            if ($chain_stats->periods != $block_stats->periods) {$valid = false;}
            if ($chain_stats->blocksNumber != $block_stats->blocksNumber) {$valid = false;}
            if ($chain_stats->txNumber != $block_stats->txNumber) {$valid = false;}
            if ($chain_stats->blocksSizeTotal != $block_stats->blocksSizeTotal) {$valid = false;}
            if (@cdec($chain_stats->blockRewards) != @cdec($block_stats->blockRewards)) {$valid = false;}
            if (@cdec($chain_stats->movementsTotal) != @cdec($block_stats->movementsTotal)) {$valid = false;}
            if (@cdec($chain_stats->cdd) != @cdec($block_stats->cdd)) {$valid = false;}
            if (@cdec($chain_stats->coincirculation) != @cdec($block_stats->coincirculation)) {$valid = false;}
        } else {
            $valid = false;
        }
        
        //if ($valid) { echo "valid\n";} else { echo "invalid\n";}

        if (!$valid){
            global $min_time;
            // validate previous 
            $prev_timestamp = $chain_stats->_id - $granularity_sec;
            if ($prev_timestamp >= $min_time){
                $prev_stats = db_getChainStats($prev_timestamp);
                if (count($prev_stats)>0){
                    $prev_stats = $prev_stats[0];
                } else {
                    $prev_stats = (object)["_id"=>$prev_timestamp];
                }
                $result = ui_validateChainStats($prev_stats,$granularity_sec);
                //echo date("Y-m-d",$chain_stats->_id).": ";
                if (!is_null($block_stats)){
                    // calculate extensions
                    $block_stats = ui_calculateBlockStatsExtensions($block_stats,$granularity_sec);
                    // record $chain_stats
                    $result = db_updateChainStats($block_stats);
                    //echo "re-calculated\n";
                } else {
                    $result = db_deleteChainStats($chain_stats->_id);
                    //echo "deleted\n";
                }
                return true;
            } else {
                if (!is_null($block_stats)){
                    // calculate extensions
                    $block_stats = ui_calculateBlockStatsExtensions($block_stats,$granularity_sec);
                    // record $chain_stats
                    $result = db_updateChainStats($chain_stats);
                    return true;
                }
            }

        } else {
            return true;
        }

    }
    function ui_calculateBlockStats($timestamp, $granularity_sec){
        $block_stats = db_getBlockStatsAggregatesByGranularity($timestamp,$timestamp+$granularity_sec,$granularity_sec);
        if (count($block_stats)>0){
            return $block_stats[0];
        } else {
            return null;
        }
    }
    function ui_calculateBlockStatsExtensions($block_stats, $granularity_sec){
        $tx_types = db_getTxTypesAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($tx_types)>0) {
            foreach ($tx_types as $type){
                $block_stats->txTypes[$type->_id->t] = $type->n;
            }   
        }
 
        $tx_sizes = db_getTxSizesAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($tx_sizes)>0) {
            $block_stats->feeSubjectBytes = 0;
            foreach ($tx_sizes as $type){
                $block_stats->txSizes[$type->_id->t] = $type->n;
                if (!in_array($type->_id->t, ['nonstandard','reward','genesis'])){
                    $block_stats->feeSubjectBytes += $type->n;
                }
            }   
        }
 
        $vout_types = db_getVoutTypesAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($vout_types)>0) {
            foreach ($vout_types as $type){
                $block_stats->voutTypes[$type->_id->t] = $type->n;
            }   
        }
 
        $blk_versions = db_getBlockVersionsAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($blk_versions)>0) {
            foreach ($blk_versions as $ver){
                // several rolled versions collapse onto one real version: add, never assign
                $b_ver = maskBlockVersion($ver->_id->v);
                if (isset($block_stats->blockVersions[$b_ver])) {
                    $block_stats->blockVersions[$b_ver] += $ver->n;
                } else {
                    $block_stats->blockVersions[$b_ver] = $ver->n;
                }
            }   
        }
 
        $asset_types = db_getAssetTypesAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($asset_types)>0) {
            foreach ($asset_types as $type){
               $block_stats->assetTypes[$type->_id->t] = $type->n;
               if (array_key_exists("total",$block_stats->assetTypes)){$block_stats->assetTypes["total"]+=$type->n;}else{$block_stats->assetTypes["total"]=$type->n;}

               // SIP-048
               if (!in_array($type->_id->t,['regular_admin','subasset_admin'])){
                   if (array_key_exists("non-admin",$block_stats->assetTypes)){$block_stats->assetTypes["non-admin"]+=$type->n;}else{$block_stats->assetTypes["non-admin"]=$type->n;}
               }
               // eof SIP-048
            }   
        }
 
        $blk_types = db_getBlockTypesAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($blk_types)>0) {
            foreach ($blk_types as $type){
                $block_stats->blockTypes[$type->_id->v] = $type->n;
                if ($type->_id->v == "PoS" && $type->n != 0 && isset($block_stats->stakeBaseTotal)){
                    $block_stats->avgStakeBase = @cmdec(@cdec($block_stats->stakeBaseTotal)/$type->n);
                    $block_stats->avgStakeReward = @cmdec(@cdec($block_stats->stakeRewardsTotal)/$type->n);
                }
            }   
        }
 
        $chain_stats = db_getChainMetricsAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($chain_stats)>0) {
           $chain = $chain_stats[0];
           if (isset($chain->avgHashrate) && !is_null($chain->avgHashrate)) {$block_stats->avgHashrate = @cmdec(@cdec($chain->avgHashrate));}
           if (isset($chain->avgDifficulty) && !is_null($chain->avgDifficulty)) { $block_stats->avgDifficulty = @cmdec(@cdec($chain->avgDifficulty));}
           $block_stats->avgMasternodeCount = (isset($chain->avgMasternodeCount) && !is_null($chain->avgMasternodeCount)) ? @cdec($chain->avgMasternodeCount)->toInt() : 0;
           $block_stats->avgMasternodeCountEnabled = (isset($chain->avgMasternodeCountEnabled) && !is_null($chain->avgMasternodeCountEnabled)) ? @cdec($chain->avgMasternodeCountEnabled)->toInt() : 0;
           if ($block_stats->avgMasternodeCount != 0 && isset($block_stats->mnRewardsTotal)) {
               $block_stats->avgMnReward = @cmdec(@cdec($block_stats->mnRewardsTotal)/$block_stats->avgMasternodeCount);
           }
        }
 
        $markets = db_getMarketAggregatesByGranularity($block_stats->_id,$block_stats->_id+$granularity_sec, $granularity_sec);
        if (count($markets)>0){
            $market = $markets[0];
            if (isset($market->usd)) {$block_stats->btcUsd = $market->usd;}
            if (isset($market->vwap)) {$block_stats->vwapBtc = $market->vwap;}
            if (isset($market->vwap_usd)) {$block_stats->vwapUsd = $market->vwap_usd;}
        }
 
        return $block_stats;
    }

    function ui_calculateChainStatsOnDemand($from_time, $to_time, $granularity_sec){
        global $settings;
        $precision = (int)$settings["default_precision"];
        $res = new stdClass();

        // DEFAULTS //
            // $from_time = 0;//1514998800;
            // $to_time = time();//1515654000;
            // $granularity_sec = 86400;
            // $to_time = ($to_time - $to_time % $granularity_sec) + $granularity_sec;

            //$ref_timestamps = array();

            $res->blockStats_data = array();

            $res->txTypes_data = array();
            $res->txTypes = array();

            $res->voutTypes_data = array();
            $res->voutTypes = array();

            $res->blockVersions_data = array();
            $res->blockVersions = array();

            $res->blockTypes_data = array();
            $res->blockTypes = array();

            $res->moveTypes_data = array();
            $res->moveTypes = array();

            $res->assetTypes_data = array();
            $res->assetTypes = array();

            //$apt->createTimer("db_getBlockStatsAggregatesByGranularity",1);
            $block_stats = db_getBlockStatsAggregatesByGranularity($from_time,$to_time,$granularity_sec);
            //$apt->stopTimer("db_getBlockStatsAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getBlockStatsAggregatesByGranularity");

            //$apt->createTimer("db_getTxTypesAggregatesByGranularity",1);
            $tx_types = db_getTxTypesAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getTxTypesAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getTxTypesAggregatesByGranularity");

            //$apt->createTimer("db_getVoutTypesAggregatesByGranularity",1);
            $vout_types = db_getVoutTypesAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getVoutTypesAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getVoutTypesAggregatesByGranularity");

            //$apt->createTimer("db_getBlockVersionsAggregatesByGranularity",1);
            $blk_versions = db_getBlockVersionsAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getBlockVersionsAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getBlockVersionsAggregatesByGranularity");

            //$apt->createTimer("db_getMarketAggregatesByGranularity",1);
            $markets = db_getMarketAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getMarketAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getMarketAggregatesByGranularity");

            //$apt->createTimer("db_getChainMetricsAggregatesByGranularity",1);
            $chain_stats = db_getChainMetricsAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getChainMetricsAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getChainMetricsAggregatesByGranularity");

            //$apt->createTimer("db_getAssetTypesAggregatesByGranularity",1);
            $asset_types = db_getAssetTypesAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getAssetTypesAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getAssetTypesAggregatesByGranularity");

            //$apt->createTimer("db_getBlockTypesAggregatesByGranularity",1);
            $blk_types = db_getBlockTypesAggregatesByGranularity($from_time,$to_time, $granularity_sec);
            //$apt->stopTimer("db_getBlockTypesAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getBlockTypesAggregatesByGranularity");

            if ((count($block_stats)+count($chain_stats)+count($markets))>0){

                // process tx_types
                if (count($tx_types)>0){
                    foreach ($tx_types as $txType){
                        $ts_ms = $txType->_id->ts;
                        $type = $txType->_id->t;
                        $res->txTypes_data[$ts_ms]["date"] = $ts_ms*1000;
                        //if (array_key_exists($ts_ms,$txTypes_data)){
                            $res->txTypes_data[$ts_ms][$type] = $txType->n;
                            if (!in_array($type,$res->txTypes)){
                                array_push($res->txTypes, $type);
                            }
                            if (in_array($type,["new_asset","transfer_asset","reissue_asset"])){
                                $stype = "asset";
                                if (array_key_exists($stype,$res->txTypes_data[$ts_ms])){
                                    $res->txTypes_data[$ts_ms][$stype] += $txType->n;
                                } else {
                                    $res->txTypes_data[$ts_ms][$stype] = $txType->n;
                                }
                                if (!in_array($stype,$res->txTypes)){
                                    array_push($res->txTypes, $stype);
                                }
                            }
                        //}
                    }
                }

                foreach ($block_stats as $stats){
                    $ts_ms = $stats->_id;
                    $res->blockStats_data[$ts_ms]["date"] = $ts_ms * 1000;
                        $measuredPeriod = (isset($stats->periods)) ? ($stats->periods*3600) : $granularity_sec;
                        if (isset($stats->txNumber)) {$res->blockStats_data[$ts_ms]["txps"] = (@cdec($stats->txNumber)/$measuredPeriod)->toFixed(3);}
                        $rtxNumber = $stats->txNumber - ( (isset($res->txTypes_data[$ts_ms]["reward"])) ? $res->txTypes_data[$ts_ms]["reward"] : 0 ) - ( (isset($res->txTypes_data[$ts_ms]["nonstandard"])) ? $res->txTypes_data[$ts_ms]["nonstandard"] : 0 );
                        $res->blockStats_data[$ts_ms]["rtxps"] = (@cdec($rtxNumber)/$measuredPeriod)->toFixed(3);

                        if (isset($stats->addressCount) && $stats->addressCount>=0) {$res->blockStats_data[$ts_ms]["acnt"] = $stats->addressCount;}
                        if (isset($stats->groupCount) && $stats->groupCount>=0) {$res->blockStats_data[$ts_ms]["gcnt"] = $stats->groupCount;}
                        if (isset($stats->blocksNumber) && isset($stats->blocksSizeTotal) && $stats->blocksNumber>0) {$res->blockStats_data[$ts_ms]["avgbs"] = (@cdec($stats->blocksSizeTotal)/@cdec($stats->blocksNumber))->toFixed(0);}
                        if (isset($stats->cdd)) {$cdd = @cdec($stats->cdd); if ( $cdd->round(0) > 0 ){$res->blockStats_data[$ts_ms]["cdd"] = $cdd->toFixed(0);}}
                        if (isset($stats->cdd) && isset($stats->coincirculation)) {$cc = @cdec($stats->coincirculation); 
                            if ($cc!=0) {
                                $res->blockStats_data[$ts_ms]["ccirc"] = $cc->toFixed(0);
                                $acdd = @cdec($stats->cdd)/$cc;  
                                if ($acdd->round(3)>0){
                                    $res->blockStats_data[$ts_ms]["acdd"] = (@cdec($stats->cdd)/$cc)->toFixed(3);
                                }
                            }
                        }
                        if (isset($stats->burned) ) {$res->blockStats_data[$ts_ms]["cburn"] = (@cdec($stats->burned))->toFixed(0);} 
                        if (isset($stats->coinsupply) ) {$res->blockStats_data[$ts_ms]["csupl"] = (@cdec($stats->coinsupply))->toFixed(0);} 

                        if (isset($stats->movementsTotal)){
                            $move = @cdec($stats->movementsTotal);
                            
                            if ($move > 0){
                                if (!array_key_exists(99,$res->moveTypes)){ $res->moveTypes[99] = ["name"=>"Transfer", "field"=>"rtx"];}
                                if (isset($stats->powRewardsTotal)) {
                                    $pow = @cdec($stats->powRewardsTotal);
                                    if ($pow > 0) {
                                        if (!array_key_exists(0,$res->moveTypes)){ $res->moveTypes[0] = ["name"=>"PoW Rewards", "field"=>"pow"];}
                                        $res->blockStats_data[$ts_ms]["pow"] = $pow->toFixed(0);
                                    }
                                }
                                if (isset($stats->stakeRewardsTotal)) {
                                    $pos = @cdec($stats->stakeRewardsTotal);
                                    if ($pos > 0){
                                        if (!array_key_exists(1,$res->moveTypes)){ $res->moveTypes[1] = ["name"=>"PoS Rewards", "field"=>"pos"];}
                                        $res->blockStats_data[$ts_ms]["pos"] = $pos->toFixed(0);
                                    }
                                }
                                if (isset($stats->mnRewardsTotal)) {
                                    $mn = @cdec($stats->mnRewardsTotal);
                                    if ($mn > 0) {
                                        if (!array_key_exists(2,$res->moveTypes)){ $res->moveTypes[2] = ["name"=>"MN Rewards", "field"=>"mn"];}
                                        $res->blockStats_data[$ts_ms]["mn"] = $mn->toFixed(0);
                                    }
                                }
                                if (isset($stats->devRewardsTotal)) {
                                    $dev = @cdec($stats->devRewardsTotal);
                                    if ($dev > 0){
                                        if (!array_key_exists(3,$res->moveTypes)){ $res->moveTypes[3] = ["name"=>"Dev Rewards", "field"=>"dev"];}
                                        $res->blockStats_data[$ts_ms]["dev"] = $dev->toFixed(0);
                                    }
                                }
                                $res->blockStats_data[$ts_ms]["rtx"] = @cdec($stats->movementsRegularTotal)->toFixed(0);
                                if (isset($stats->feeTotal) && isset($stats->feeSubjectBytes) && $stats->feeSubjectBytes>0){
                                    $res->blockStats_data[$ts_ms]["fpkb"] = ((@cdec($stats->feeTotal))/@cdec($stats->feeSubjectBytes))->toFixed($precision);
                                }
                            }
                        }
                        //$res->blockStats_data[$ts_ms]["astcnt"] = (isset($stats->assetCount) && $stats->assetCount>=0) ? $stats->assetCount/2 : 0;
                        if (isset($stats->stakeBaseTotal)) {$res->blockStats_data[$ts_ms]["sbsum"] = (@cdec($stats->stakeBaseTotal))->toString();} 
                        if (isset($stats->stakeRewardsTotal)) {$res->blockStats_data[$ts_ms]["srsum"] = (@cdec($stats->stakeRewardsTotal))->toString();} 
                }



                // process vout_types
                if (count($vout_types)>0){
                    //$res->voutTypes_data = $ref_timestamps;
                    foreach ($vout_types as $voutType){
                        $ts_ms = $voutType->_id->ts;
                        $type = $voutType->_id->t;
                        $res->voutTypes_data[$ts_ms]["date"] = $ts_ms*1000;
                        //if (array_key_exists($ts_ms,$voutTypes_data)){
                            $res->voutTypes_data[$ts_ms][$type] = $voutType->n;
                            if (!in_array($type,$res->voutTypes)){
                                array_push($res->voutTypes, $type);
                            }
                        //}
                    }
                }

                // process blk_versions
                if (count($blk_versions)>0){
                    //$blockVersions_data = $ref_timestamps;
                    $ver_seen = array();    // version => true; keeps the dedupe O(1)
                    foreach ($blk_versions as $blkVer){
                        $ts_ms = $blkVer->_id->ts;
                        $ver = maskBlockVersion($blkVer->_id->v);
                        $res->blockVersions_data[$ts_ms]["date"] = $ts_ms*1000;
                            if (isset($res->blockVersions_data[$ts_ms][$ver])) {
                                $res->blockVersions_data[$ts_ms][$ver] += $blkVer->n;
                            } else {
                                $res->blockVersions_data[$ts_ms][$ver] = $blkVer->n;
                            }
                            if (!isset($ver_seen[$ver])){
                                $ver_seen[$ver] = true;
                                array_push($res->blockVersions, $ver);
                            }
                    }
                }

                // process blk_types
                if (count($blk_types)>0){
                    //$blockTypes_data = $ref_timestamps;
                    foreach ($blk_types as $blkType){
                        $ts_ms = $blkType->_id->ts;
                        $type = $blkType->_id->v;
                        $res->blockTypes_data[$ts_ms]["date"] = $ts_ms*1000;
                        //if (array_key_exists($ts_ms,$res->blockTypes_data)){
                            $res->blockTypes_data[$ts_ms][$type] = $blkType->n;
                            if (!in_array($type,$res->blockTypes)){
                                array_push($res->blockTypes, $type);
                            }
                        //}
                        if ($type == "PoS" && $blkType->n != 0 && isset($res->blockStats_data[$ts_ms]["sbsum"])){
                            $res->blockTypes_data[$ts_ms]["avgsb"] = (@cdec($res->blockStats_data[$ts_ms]["sbsum"])/$blkType->n)->toString();
                            $res->blockTypes_data[$ts_ms]["avgsr"] = (@cdec($res->blockStats_data[$ts_ms]["srsum"])/$blkType->n)->toString();
                        }
                    }
                }

                // process markets
                if (count($markets)>0){
                    foreach ($markets as $market){
                        $ts_ms = $market->_id;
                        $res->blockStats_data[$ts_ms]["date"] = $ts_ms * 1000;
                        //if (array_key_exists($ts_ms,$res->blockStats_data)){
                            if (isset($market->usd)) {$res->blockStats_data[$ts_ms]["btc_usd"] = @cdec($market->usd)->toFixed(2);}
                            if (isset($market->vwap)) {$res->blockStats_data[$ts_ms]["vwap_btc"] = @cdec($market->vwap)->toFixed($precision);}
                            if (isset($market->vwap_usd)) {$res->blockStats_data[$ts_ms]["vwap_usd"] = @cdec($market->vwap_usd)->toFixed(4);}
                        //}
                    }
                }

                // process chain stats
                if (count($chain_stats)>0){
                    foreach ($chain_stats as $chain){
                        $ts_ms = (int)$chain->_id;
                        $res->blockStats_data[$ts_ms]["date"] = $ts_ms * 1000;
                        //if (array_key_exists($ts_ms,$res->blockStats_data)){
                            if (isset($chain->avgHashrate) && !is_null($chain->avgHashrate)) {$res->blockStats_data[$ts_ms]["powhr"] = @cdec($chain->avgHashrate)->toFixed(0);}
                            if (isset($chain->avgDifficulty) && !is_null($chain->avgDifficulty)) { $res->blockStats_data[$ts_ms]["powdif"] = @cdec($chain->avgDifficulty)->toFixed(3);}
                            $res->blockStats_data[$ts_ms]["mnttl"] = (isset($chain->avgMasternodeCount) && !is_null($chain->avgMasternodeCount)) ? @cdec($chain->avgMasternodeCount)->toInt() : 0;
                            $res->blockStats_data[$ts_ms]["mnena"] = (isset($chain->avgMasternodeCountEnabled) && !is_null($chain->avgMasternodeCountEnabled)) ? @cdec($chain->avgMasternodeCountEnabled)->toFixed(0) : 0;
                            if ($res->blockStats_data[$ts_ms]["mnttl"] != 0 && isset($res->blockStats_data[$ts_ms]["mn"])) {$res->blockStats_data[$ts_ms]["avgmnr"] = (@cdec($res->blockStats_data[$ts_ms]["mn"])/$res->blockStats_data[$ts_ms]["mnttl"])->toString();}
                        //}
                    }
                }

                // process asset_types
                if (count($asset_types)>0){
                    //$res->assetTypes_data = $ref_timestamps;
                    foreach ($asset_types as $assetType){
                        $ts_ms = $assetType->_id->ts;
                        $type = $assetType->_id->t;
                        $res->assetTypes_data[$ts_ms]["date"] = $ts_ms*1000;
                        //if (array_key_exists($ts_ms,$assetTypes_data)){
                            $res->assetTypes_data[$ts_ms][$type] = $assetType->n;
                            if (array_key_exists("total",$res->assetTypes_data[$ts_ms])){
                                $res->assetTypes_data[$ts_ms]["total"]+=$assetType->n;
                            }else{
                                $res->assetTypes_data[$ts_ms]["total"]=$assetType->n;
                            }
                            if (!in_array($type,$res->assetTypes)){
                                array_push($res->assetTypes, $type);
                            }
                            // SIP-048
                            if (!in_array($type,['regular_admin','subasset_admin'])){
                                if (array_key_exists("non-admin",$res->assetTypes_data[$ts_ms])){$res->assetTypes_data[$ts_ms]["non-admin"]+=$assetType->n;}else{$res->assetTypes_data[$ts_ms]["non-admin"]=$assetType->n;}
                            }
                            // eof SIP-048
                        //}
                    }
                }
            }
            //$apt->stopTimer("preprocessing");
        // EOF DEFAULT


        return $res;
    }

    function ui_calculateCoinCirculationOnDemand($from_time, $to_time, $granularity_sec){
        global $settings;
        $precision = (int)$settings["default_precision"];
        $res = new stdClass();

            $res->blockStats_data = array();

            //$apt->createTimer("db_getBlockStatsAggregatesByGranularity",1);
            $block_stats = db_getBlockStatsAggregatesByGranularity($from_time,$to_time,$granularity_sec);

            //$apt->stopTimer("db_getBlockStatsAggregatesByGranularity");
            //$z = $apt->getDurationSeconds("db_getBlockStatsAggregatesByGranularity");

            if (count($block_stats)>0){

                foreach ($block_stats as $stats){
                    $ts_ms = $stats->_id;
                    $res->blockStats_data[$ts_ms]["date"] = $ts_ms * 1000;
                    $measuredPeriod = (isset($stats->periods)) ? ($stats->periods*3600) : $granularity_sec;
                    if (isset($stats->coincirculation)) {
                        $res->blockStats_data[$ts_ms]["ccirc"] = @cdec($stats->coincirculation)->toFixed(0);
                    }
                        if (isset($stats->burned) ) {$res->blockStats_data[$ts_ms]["cburn"] = (@cdec($stats->burned))->toFixed(0);} 
                        if (isset($stats->coinsupply) ) {$res->blockStats_data[$ts_ms]["csupl"] = (@cdec($stats->coinsupply))->toFixed(0);} 
                }
            }
            //$apt->stopTimer("preprocessing");
        // EOF DEFAULT

        return $res;
    }
    function ui_calculateCoinCirculationChartData($apt){
        global $settings;
        $res = new stdClass();
        $apt->createTimer("db_getLastBlocks(1,0)",2);
        $last_block = db_getLastBlocks(1,0);
        $apt->stopTimer("db_getLastBlocks(1,0)");
        $apt->createTimer("db_getBlockByHeight(0)",2);
        $genesis = db_getBlockByHeight(0);
        $apt->stopTimer("db_getBlockByHeight(0)");

        if (count($last_block)>0 && count($genesis)>0){

            $to_time = time();//1515654000;
            $granularity_sec = 86400;

            $min_timestamp = ($genesis[0]->block_time_sec - $genesis[0]->block_time_sec % $granularity_sec);
            $max_timestamp = ($to_time - $to_time % $granularity_sec) + $granularity_sec;
            $last_timestamp = $last_block[0]->block_time_sec - $last_block[0]->block_time_sec % $granularity_sec; 
            // create ref timestamps from genesis block time
            $ref_timestamps = array();

            // fill reference timestamps
            $apt->createTimer("fill_ref_timestamps",2);
            for ($ts = $min_timestamp; $ts < $max_timestamp; $ts += $granularity_sec){
                $ts_ms = $ts*1000;
                $ref_timestamps[$ts] = ["date" => $ts_ms];
            }
            ksort($ref_timestamps);
            $apt->stopTimer("fill_ref_timestamps");

            if (isset($settings["calculate_chain_stats"]) && $settings["calculate_chain_stats"]){    
                // load from chainstats
                $apt->createTimer("db_getChainStatsMany",2);
                $chain_stats = db_getChainStatsMany($min_timestamp,$max_timestamp);
                $apt->stopTimer("db_getChainStatsMany");

                if (count($chain_stats)>0){
                    $apt->createTimer("process_chain_stats",2);
                    // populate timestamps
                    $res->blockStats_data       = $ref_timestamps;

                    // iterate through chain_stats
                    foreach ($chain_stats as $cs){

                        if (isset($cs->coincirculation)) {
                            $cs->coincirculation = @cdec($cs->coincirculation);
                            $res->blockStats_data[$cs->_id]["ccirc"] = $cs->coincirculation->toFixed(0);
                        }
                        if (isset($cs->burned) ) {$res->blockStats_data[$cs->_id]["cburn"] = (@cdec($cs->burned))->toFixed(0);} 
                        if (isset($cs->coinsupply) ) {$res->blockStats_data[$cs->_id]["csupl"] = (@cdec($cs->coinsupply))->toFixed(0);} 
                    }
                    $apt->stopTimer("process_chain_stats");

                    // check if data is complete
                    if ($chain_stats[count($chain_stats)-1]->_id != $max_timestamp-$granularity_sec){
                        // calculate remaining on-demand
                        $apt->createTimer("calculate_remaining_on-demand",2);
                        $odres = ui_calculateCoinCirculationOnDemand($chain_stats[count($chain_stats)-1]->_id+$granularity_sec,$max_timestamp,$granularity_sec);

                        // merge blockStats_data data
                        foreach ($odres->blockStats_data as $ts=>$data){
                            //$data["date"]=$ts*1000;
                            $res->blockStats_data[$ts] = $data;
                        }

                        $apt->stopTimer("calculate_remaining_on-demand");
                    }    
                    
                    
                    
                } else {
                    // chain stats, need to calc on-demand
                    $apt->createTimer("no_chainstats_calculate_all_on-demand",2);
                    $odres = ui_calculateCoinCirculationOnDemand($min_timestamp,$max_timestamp,$granularity_sec);

                    // merge blockStats_data data
                    foreach ($odres->blockStats_data as $ts=>$data){
                        //$data["date"]=$ts*1000;
                        $res->blockStats_data[$ts] = $data;
                    }

                    //calculateAllOnDemand($ref_timestamps,$min_timestamp,$max_timestamp,$granularity_sec);
                    $apt->stopTimer("no_chainstats_calculate_all_on-demand");
                }
            } else {
                // calculate all on-demand
                $apt->createTimer("calculate_all_on-demand",2);

                $odres = ui_calculateCoinCirculationOnDemand($min_timestamp,$max_timestamp,$granularity_sec);

                // merge blockStats_data data
                foreach ($odres->blockStats_data as $ts=>$data){
                    //$data["date"]=$ts*1000;
                    $res->blockStats_data[$ts] = $data;
                }

                //calculateAllOnDemand($ref_timestamps,$min_timestamp,$max_timestamp,$granularity_sec);
                $apt->stopTimer("calculate_all_on-demand");

            }

            // arrange data
            $apt->createTimer("arrange_data",2);

            ksort($res->blockStats_data);
            $res->blockStats_data       = array_values($res->blockStats_data);

            $apt->stopTimer("arrange_data");
            $z = $apt->getDurationSeconds("arrange_data");

        }

        $res->apt = $apt;

        return $res;
    }


  // Host Requests
    function getOsVersion(){
        if (false == function_exists("shell_exec") || false == is_readable("/etc/os-release")) {
            return null;
        }

        $os = shell_exec('cat /etc/os-release');
        $listIds    = preg_match_all('/.*=/', $os, $matchListIds);
        $listIds    = $matchListIds[0];

        $listVal    = preg_match_all('/=.*/', $os, $matchListVal);
        $listVal    = $matchListVal[0];

        array_walk($listIds, function(&$v, $k){
            $v = strtolower(str_replace('=', '', $v));
        });

        array_walk($listVal, function(&$v, $k){
            $v = preg_replace('/=|"/', '', $v);
        });

        return array_combine($listIds, $listVal);

    }
    function getCpuLoad($interval_sec){
        
        $load = new stdClass();
        $stat1 = file('/proc/stat'); 
        usleep(floor($interval_sec*1000000));
        $stat2 = file('/proc/stat'); 
        $info1 = explode(" ", preg_replace("!cpu +!", "", $stat1[0])); 
        $info2 = explode(" ", preg_replace("!cpu +!", "", $stat2[0])); 
        $dif = array(); 
        $dif['user'] = $info2[0] - $info1[0]; 
        $dif['nice'] = $info2[1] - $info1[1]; 
        $dif['sys'] = $info2[2] - $info1[2]; 
        $dif['idle'] = $info2[3] - $info1[3]; 
        $total = array_sum($dif); 
        $load->user = 100*$dif['user']/$total;
        $load->nice = 100*$dif['nice']/$total;
        $load->system = 100*$dif['sys']/$total;
        $load->idle = 100*$dif['idle']/$total;
        return $load;
    }
    function getHostAddress(){
        global $settings;
        if (!empty($settings['explorer_address'])){
            return $settings['explorer_address'];
        } else {
            $protocol   = '';
            $address    = '';

            /* REQUEST_SCHEME is an Apache/nginx variable. It is absent under PHP's
               built-in server and under some FastCGI setups, where reading it raised
               an undefined-index warning and left the scheme empty -- so this
               returned "://host", which parse_url cannot read as an origin. Fall
               back to the HTTPS flag, which is what ui_getRootURL already does. */
            $protocol = isset($_SERVER['REQUEST_SCHEME'])
                ? $_SERVER['REQUEST_SCHEME']
                : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
            if (array_key_exists('HTTP_X_FORWARDED_PROTO',$_SERVER)){
                $protocol = $_SERVER['HTTP_X_FORWARDED_PROTO'];
            }


            $possibleHostSources = array('HTTP_X_FORWARDED_HOST', 'HTTP_HOST', 'SERVER_NAME', 'SERVER_ADDR');
            $sourceTransformations = array(
                "HTTP_X_FORWARDED_HOST" => function($value) {
                    $elements = explode(',', $value);
                    return trim(end($elements));
                }
            );
            foreach ($possibleHostSources as $source)
            {
                if (!empty($address)) break;
                if (empty($_SERVER[$source])) continue;
                $address = $_SERVER[$source];
                if (array_key_exists($source, $sourceTransformations))
                {
                    $address = $sourceTransformations[$source]($address);
                } 
            }

            // Remove port number from host
            // $address = preg_replace('/:\d+$/', '', $address);
            return trim($protocol.'://'.$address);
        }
    }
    // 

  // --- LOGGING --- 
    function ui_LogPageEvent($ip, $page, $duration, $args = array()){
        $event = new stdClass();
        $event->timestamp = time();
        $event->ip = $ip;
        $event->page = $page;
        $event->duration = $duration;
        $event->args = log_args($args);
        $event->user_agent = ui_GetUserAgent();
        $event->browser = ui_GetBrowser();

        // Usage logging must never take a page down when a caller lacks the DB layer.
        if (function_exists('db_recordPageLog')) {
            db_recordPageLog($event);
        }

    }

  // CACHING
    function ui_CreateTopAddressesCache(){
        global $settings;
        $precision = (int)$settings["overview_precision"];
        $ut = new TimeTracker();
        $ut->createTimer("total",0);
        $cache = new stdClass();
        $cache->t = milliseconds();
        $cache->last_block = new stdClass();
        $cache->last_block->number = -1;
        $cache->last_block->hash = "";

        // last db block number and hash
        $ut->createTimer("db_getLastBlocks(1)",1);
        $db_block = db_getLastBlocks(1);
        $ut->stopTimer("db_getLastBlocks(1)",null);
        if (count($db_block) > 0){
               
            // only can create cache if any block processed
            $cache->last_block->number = $db_block[0]->block_ix;
            $cache->last_block->hash = $db_block[0]->_id;

            // last RPC block - not needed at creating the cache
            // db coin supply
            $db_supply = db_getDbCoinSupply(); 
            $cache->coin_supply = new stdClass();
            $cache->coin_supply->circulation = splitFloat(@cmdec($db_supply->coincirculation),$precision,$precision);
            $cache->coin_supply->pow_supply = splitFloat(@cmdec($db_supply->pow_supply), $precision, $precision);
            $cache->coin_supply->pos_supply = splitFloat(@cmdec($db_supply->pos_supply), $precision, $precision);
            $cache->coin_supply->illegal_supply = splitFloat(@cmdec($db_supply->illegal_supply), $precision, $precision);
            $cache->coin_supply->burned = splitFloat(@cmdec($db_supply->burned), $precision, $precision);
            $cache->coin_supply->zerocoin_supply = splitFloat(@cmdec($db_supply->zerocoinsupply), $precision, $precision);
            $cache->coin_supply->shield_supply = splitFloat(@cmdec($db_supply->shieldsupply), $precision, $precision);
            $cache->coin_supply->credit_pool_supply = splitFloat(@cmdec($db_supply->creditpoolsupply), $precision, $precision);
            if (isset($db_supply->airdrop_supply)){
                $cache->coin_supply->airdrop_supply = splitFloat(@cmdec($db_supply->airdrop_supply), $precision, $precision);
            }

            // masternode count
            // to calculate locked coins
            if (array_key_exists("masternode_collateral",$settings)) {
              $masternode_locked_coins = @cdec(0);
              try{
                $masternode_collateral =  getCollateralAmount(); // 2.0.167
              } catch (Exception $e) {
                $masternode_collateral = @cdec(0);
              }

              // tiered masternodes
              if (is_array($masternode_collateral)){
                $masternode_count = ui_getMasternodeCount();
                if (isset($masternode_count->detailed)){
                  foreach ($masternode_count->detailed as $tier => $count){
                    if (isset($count->total)){
                      $tier_collateral = isset($masternode_collateral[$tier])?$masternode_collateral[$tier]:$masternode_collateral["regular"];
                      $tier_count = $count->total;
                      $masternode_locked_coins = $masternode_locked_coins + @cdec($tier_count * $tier_collateral);
                    }
                  }
                }
              } else {
                // single collateral
                $masternodes_total = ui_getMasternodeCount()->total;
                $rpc_masternode_count = (is_numeric($masternodes_total))?intval($masternodes_total):0;
                $masternode_locked_coins = @cdec($rpc_masternode_count * $masternode_collateral);
              }

              $cache->coin_supply->masternode_locked_coins = splitFloat(@cmdec($masternode_locked_coins),$precision, $precision);
              if (@cdec($cache->coin_supply->circulation->number) > 0 && $masternode_locked_coins > 0){ 
                $cache->coin_supply->masternode_locked_percent = splitFloat(@cmdec(@cdec($cache->coin_supply->masternode_locked_coins->number)/@cdec($cache->coin_supply->circulation->number)*100),$precision, $precision);
              } else {
                $cache->coin_supply->masternode_locked_percent = splitFloat(@cmdec(0),$precision, $precision);
              }
            }
             

            // top 100 addresses
            $ut->createTimer("db_getAddresesWithTopBalance(100,0,f,t)",1);
            $top_addresses = db_getAddresesWithTopBalance(100,0,false,true);
            $ut->stopTimer("db_getAddresesWithTopBalance(100,0,f,t)");

            $ut->createTimer("calculateTopAddressesDistribution",1);
            $cache->top_addresses = array();
            $n = 0;
            $cache->distribution = new stdClass();
            $cache->distribution->q1 = new stdClass();
            $cache->distribution->q1->amount = @cdec(0);
            $cache->distribution->q1->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q2 = new stdClass();
            $cache->distribution->q2->amount = @cdec(0);
            $cache->distribution->q2->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q3 = new stdClass();
            $cache->distribution->q3->amount = @cdec(0);
            $cache->distribution->q3->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q4 = new stdClass();
            $cache->distribution->q4->amount = @cdec(0);
            $cache->distribution->q4->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->other = new stdClass();
            $cache->distribution->other->amount = @cdec(0);
            $cache->distribution->other->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q_total = new stdClass();
            $cache->distribution->q_total->amount = @cdec(0);
            $cache->distribution->q_total->percent = splitFloat(0, $precision, $precision);

            $ut->createTimer("db_getAddressGroupTags",2);
            foreach ($top_addresses as $addr){
                $rank = $n+1;
                $address = new stdClass();
                $address->rank = $rank;
                $address->addr = $addr->_id;
                $address->alias = (isset($addr->alias))?$addr->alias:null;
                $address->group_id = $addr->group_id;
                $ut->continueTimer("db_getAddressGroupTags");
                $grp = db_getAddressGroupTags($addr->group_id);
                if (isset($grp->tags) && count($grp->tags) > 0){
                    $address->tags = $grp->tags;
                } else {
                    $address->tags = array();
                }
                $ut->stopTimer("db_getAddressGroupTags");
                $address->bal = splitFloat($addr->balance, $precision, $precision);
                $address->bal_percent = splitFloat(@cdec($addr->balance)/$db_supply->coincirculation*100, $precision, $precision);
                $cache->top_addresses[$rank] = $address;
                if ($n <= 24){
                    $cache->distribution->q1->amount += @cdec($addr->balance);
                } else if($n > 24 && $n <= 49){
                    $cache->distribution->q2->amount += @cdec($addr->balance);
                } else if($n > 49 && $n <= 74){
                    $cache->distribution->q3->amount += @cdec($addr->balance);
                } else {
                    $cache->distribution->q4->amount += @cdec($addr->balance);
                }
                $n++;
            }

            $cache->distribution->q_total->amount =splitFloat(@cmdec($cache->distribution->q1->amount + 
                                                    $cache->distribution->q2->amount + 
                                                    $cache->distribution->q3->amount + 
                                                    $cache->distribution->q4->amount), $precision, $precision);

            $cache->distribution->other->amount = $db_supply->coincirculation - @cdec($cache->distribution->q_total->amount->number) ;
                                                    
            // calculate percents. A chain with nothing in circulation yet
            // would divide by zero here, which is fatal on PHP 8.
            if ($db_supply->coincirculation != 0) {
            $cache->distribution->q1->percent = $cache->distribution->q1->amount/$db_supply->coincirculation*100;
            $cache->distribution->q2->percent = $cache->distribution->q2->amount/$db_supply->coincirculation*100;
            $cache->distribution->q3->percent = $cache->distribution->q3->amount/$db_supply->coincirculation*100;
            $cache->distribution->q4->percent = $cache->distribution->q4->amount/$db_supply->coincirculation*100;
            $cache->distribution->q_total->percent = splitFloat(@cmdec($cache->distribution->q1->percent +
                                                                      $cache->distribution->q2->percent +
                                                                      $cache->distribution->q3->percent +
                                                                      $cache->distribution->q4->percent), 2, 2);

            $cache->distribution->other->percent = splitFloat(@cmdec(100 -$cache->distribution->q1->percent -
                                                                    $cache->distribution->q2->percent - 
                                                                    $cache->distribution->q3->percent -
                                                                    $cache->distribution->q4->percent), 2, 2);
            
            // convert amounts to splits with precision 2
            $cache->distribution->q1->amount = splitFloat(@cmdec($cache->distribution->q1->amount), 2, 2);
            $cache->distribution->q2->amount = splitFloat(@cmdec($cache->distribution->q2->amount), 2, 2);
            $cache->distribution->q3->amount = splitFloat(@cmdec($cache->distribution->q3->amount), 2, 2);
            $cache->distribution->q4->amount = splitFloat(@cmdec($cache->distribution->q4->amount), 2, 2);
            $cache->distribution->other->amount = splitFloat(@cmdec($cache->distribution->other->amount), 2, 2);

            $cache->distribution->q1->percent = splitFloat(@cmdec($cache->distribution->q1->percent), 2, 2);
            $cache->distribution->q2->percent = splitFloat(@cmdec($cache->distribution->q2->percent), 2, 2);
            $cache->distribution->q3->percent = splitFloat(@cmdec($cache->distribution->q3->percent), 2, 2);
            $cache->distribution->q4->percent = splitFloat(@cmdec($cache->distribution->q4->percent), 2, 2);
            }
            // end calculate percents
            $ut->stopTimer("calculateTopAddressesDistribution");
        }

        // record current cache
        $ut->createTimer("db_recordTopAddressesCache()",1);
        db_recordTopAddressesCache($cache);
        $ut->stopTimer("db_recordTopAddressesCache()");
        $ut->stopTimer("total");
        //echo json_encode($tt->getCollection());
        return $cache;
    }

    function ui_GetTopAddressesData(){
        $t = milliseconds();
        // get cache
        $data = null;
        $cache = db_getTopAddressesCache();
        if (count($cache)>0){
            if (isset($cache[0]->data)){
                $data = $cache[0]->data;  
            }
        }

        $outdated = false;
        if ($data != null){
            // check chache is not outdated

            // // get last db block
            // $last_blocks = db_getLastBlocks(1);            

            // // check height if height and block hash are the same
            // if (count($last_blocks)>0){
            //     $last_block = $last_blocks[0];
            //     if ($last_block->block_ix> -1 && ($last_block->block_ix != $data->last_block->number || $last_block->_id != $data->last_block->hash)){
            //         $outdated = true;
            //     }
            // } 
            // if cache is older than 2 minutes, we consider it outdated
            if (isset($data->t) && is_numeric($data->t)&&milliseconds()-$data->t >= 120000){
                $outdated = true;
            }
        }

        if ($data != null && !$outdated){
            // if cache is ok - return it
            return $data;
            
        }

        // if outdated or no cache, create new cache and return it
        $data = ui_CreateTopAddressesCache();
        return $data;
    }

    function ui_CreateTopAddressGroupsCache(){
        global $settings;
        $precision = (int)$settings["overview_precision"];
        $ut = new TimeTracker();
        $ut->createTimer("total",0);
        $cache = new stdClass();
        $cache->t = milliseconds();
        $cache->last_block = new stdClass();
        $cache->last_block->number = -1;
        $cache->last_block->hash = "";

        // last db block number and hash
        $ut->createTimer("db_getLastBlocks(1)",1);
        $db_block = db_getLastBlocks(1);
        $ut->stopTimer("db_getLastBlocks(1)",null);
        if (count($db_block) > 0){

            // only can create cache if any block processed
            $cache->last_block->number = $db_block[0]->block_ix;
            $cache->last_block->hash = $db_block[0]->_id;

             // last RPC block - not needed at creating the cache
            // db coin supply
            $db_supply = db_getDbCoinSupply(); 
            $cache->coin_supply = new stdClass();
            $cache->coin_supply->circulation = splitFloat(@cmdec($db_supply->coincirculation),$precision,$precision);
            $cache->coin_supply->pow_supply = splitFloat(@cmdec($db_supply->pow_supply), $precision, $precision);
            $cache->coin_supply->pos_supply = splitFloat(@cmdec($db_supply->pos_supply), $precision, $precision);
            $cache->coin_supply->illegal_supply = splitFloat(@cmdec($db_supply->illegal_supply), $precision, $precision);
            $cache->coin_supply->burned = splitFloat(@cmdec($db_supply->burned), $precision, $precision);
            $cache->coin_supply->zerocoin_supply = splitFloat(@cmdec($db_supply->zerocoinsupply), $precision, $precision);
            $cache->coin_supply->shield_supply = splitFloat(@cmdec($db_supply->shieldsupply), $precision, $precision);
            $cache->coin_supply->credit_pool_supply = splitFloat(@cmdec($db_supply->creditpoolsupply), $precision, $precision);
            if (isset($db_supply->airdrop_supply)){
                $cache->coin_supply->airdrop_supply = splitFloat(@cmdec($db_supply->airdrop_supply), $precision, $precision);
            }

            // masternode count
            // to calculate locked coins
            if (array_key_exists("masternode_collateral",$settings)) {
              $masternode_locked_coins = @cdec(0);
              try{
                $masternode_collateral =  getCollateralAmount(); // 2.0.167
              } catch (Exception $e) {
                $masternode_collateral = @cdec(0);
              }

              // tiered masternodes
              if (is_array($masternode_collateral)){
                $masternode_count = ui_getMasternodeCount();
                if (isset($masternode_count->detailed)){
                  foreach ($masternode_count->detailed as $tier => $count){
                    if (isset($count->total)){
                      $tier_collateral = isset($masternode_collateral[$tier])?$masternode_collateral[$tier]:$masternode_collateral["regular"];
                      $tier_count = $count->total;
                      $masternode_locked_coins = $masternode_locked_coins + @cdec($tier_count * $tier_collateral);
                    }
                  }
                }
              } else {
                // single collateral
                $masternodes_total = ui_getMasternodeCount()->total;
                $rpc_masternode_count = (is_numeric($masternodes_total))?intval($masternodes_total):0;
                $masternode_locked_coins = @cdec($rpc_masternode_count * $masternode_collateral);
              }

              $cache->coin_supply->masternode_locked_coins = splitFloat(@cmdec($masternode_locked_coins),$precision, $precision);
              if (@cdec($cache->coin_supply->circulation->number) > 0 && $masternode_locked_coins > 0){ 
                $cache->coin_supply->masternode_locked_percent = splitFloat(@cmdec(@cdec($cache->coin_supply->masternode_locked_coins->number)/@cdec($cache->coin_supply->circulation->number)*100),$precision, $precision);
              } else {
                $cache->coin_supply->masternode_locked_percent = splitFloat(@cmdec(0),$precision, $precision);
              }
            }
            
            $ut->createTimer("db_getTopAddressGroupsByBalance(100,0,f,t)",1);
            $top_groups = db_getTopAddressGroupsByBalance(100,0,false,true);
            $ut->stopTimer("db_getTopAddressGroupsByBalance(100,0,f,t)",null);

            $ut->createTimer("calculateTopAddressGroupssDistribution",1);
            $cache->top_groupss = array();
            $n = 0;
            $cache->distribution = new stdClass();
            $cache->distribution->q1 = new stdClass();
            $cache->distribution->q1->amount = @cdec(0);
            $cache->distribution->q1->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q2 = new stdClass();
            $cache->distribution->q2->amount = @cdec(0);
            $cache->distribution->q2->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q3 = new stdClass();
            $cache->distribution->q3->amount = @cdec(0);
            $cache->distribution->q3->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q4 = new stdClass();
            $cache->distribution->q4->amount = @cdec(0);
            $cache->distribution->q4->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->other = new stdClass();
            $cache->distribution->other->amount = @cdec(0);
            $cache->distribution->other->percent = splitFloat(0, $precision, $precision);
            $cache->distribution->q_total = new stdClass();
            $cache->distribution->q_total->amount = @cdec(0);
            $cache->distribution->q_total->percent = splitFloat(0, $precision, $precision);

            foreach ($top_groups as $grp){
                $rank = $n+1;
                $group = new stdClass();
                $group->rank = $rank;
                $group->group_id = $grp->_id;
                $group->bal = splitFloat($grp->balance, $precision, $precision);
                $group->bal_percent = splitFloat(@cdec($grp->balance)/$db_supply->coincirculation*100, $precision, $precision);
                $group->address_count = $grp->address_count;
                if (isset($grp->tags)){ $group->tags = $grp->tags; } else { $group->tags = array(); }
                $cache->top_groups[$rank] = $group;
                if ($n <= 24){
                    $cache->distribution->q1->amount += @cdec($grp->balance);
                } else if($n > 24 && $n <= 49){
                    $cache->distribution->q2->amount += @cdec($grp->balance);
                } else if($n > 49 && $n <= 74){
                    $cache->distribution->q3->amount += @cdec($grp->balance);
                } else {
                    $cache->distribution->q4->amount += @cdec($grp->balance);
                }
                $n++;
            }

            $cache->distribution->q_total->amount =splitFloat(@cmdec($cache->distribution->q1->amount + 
                                                    $cache->distribution->q2->amount + 
                                                    $cache->distribution->q3->amount + 
                                                    $cache->distribution->q4->amount), $precision, $precision);

            $cache->distribution->other->amount = $db_supply->coincirculation - @cdec($cache->distribution->q_total->amount->number) ;
                                                    
            // calculate percents. A chain with nothing in circulation yet
            // would divide by zero here, which is fatal on PHP 8.
            if ($db_supply->coincirculation != 0) {
            $cache->distribution->q1->percent = $cache->distribution->q1->amount/$db_supply->coincirculation*100;
            $cache->distribution->q2->percent = $cache->distribution->q2->amount/$db_supply->coincirculation*100;
            $cache->distribution->q3->percent = $cache->distribution->q3->amount/$db_supply->coincirculation*100;
            $cache->distribution->q4->percent = $cache->distribution->q4->amount/$db_supply->coincirculation*100;
            $cache->distribution->q_total->percent = splitFloat(@cmdec($cache->distribution->q1->percent +
                                                                      $cache->distribution->q2->percent +
                                                                      $cache->distribution->q3->percent +
                                                                      $cache->distribution->q4->percent), 2, 2);

            $cache->distribution->other->percent = splitFloat(@cmdec(100 - $cache->distribution->q1->percent -
                                                                    $cache->distribution->q2->percent - 
                                                                    $cache->distribution->q3->percent -
                                                                    $cache->distribution->q4->percent), 2, 2);
            
            // convert amounts to splits with precision 2
            $cache->distribution->q1->amount = splitFloat(@cmdec($cache->distribution->q1->amount), 2, 2);
            $cache->distribution->q2->amount = splitFloat(@cmdec($cache->distribution->q2->amount), 2, 2);
            $cache->distribution->q3->amount = splitFloat(@cmdec($cache->distribution->q3->amount), 2, 2);
            $cache->distribution->q4->amount = splitFloat(@cmdec($cache->distribution->q4->amount), 2, 2);
            $cache->distribution->other->amount = splitFloat(@cmdec($cache->distribution->other->amount), 2, 2);

            $cache->distribution->q1->percent = splitFloat(@cmdec($cache->distribution->q1->percent), 2, 2);
            $cache->distribution->q2->percent = splitFloat(@cmdec($cache->distribution->q2->percent), 2, 2);
            $cache->distribution->q3->percent = splitFloat(@cmdec($cache->distribution->q3->percent), 2, 2);
            $cache->distribution->q4->percent = splitFloat(@cmdec($cache->distribution->q4->percent), 2, 2);
            }
            $ut->stopTimer("calculateTopAddressGroupssDistribution");

        }
        
        // record current cache
        $ut->createTimer("db_recordTopAddressGroupsCache()",1);
        db_recordTopAddressGroupsCache($cache);
        $ut->stopTimer("db_recordTopAddressGroupsCache()");
        $ut->stopTimer("total");
        return $cache;
    }

    function ui_GetTopAddressGroupsData(){
        // get cache
        $data = null;
        $cache = db_getTopAddressGroupsCache();
        if (count($cache)>0){
            if (isset($cache[0]->data)){
                $data = $cache[0]->data;  
            }
        }

        $outdated = false;
        if ($data != null){
            // check chache is not outdated

            // // get last db block
            // $last_blocks = db_getLastBlocks(1);            

            // // check height if height and block hash are the same
            // if (count($last_blocks)>0){
            //     $last_block = $last_blocks[0];
            //     if ($last_block->block_ix> -1 && ($last_block->block_ix != $data->last_block->number || $last_block->_id != $data->last_block->hash)){
            //         $outdated = true;
            //     }
            // } 
            // if cache is older than 2 minutes, we consider it outdated
            if (isset($data->t) && is_numeric($data->t)&&milliseconds()-$data->t >= 120000){
                $outdated = true;
            }
        }

        if ($data != null && !$outdated){
            // if cache is ok - return it
            return $data;
            
        }

        // if outdated or no cache, create new cache and return it
        $data = ui_CreateTopAddressGroupsCache();
        return $data;
    }

    function ui_CreateMiningCache(){
        global $settings;
        $precision = (int)$settings["default_precision"];
        $ut = new TimeTracker();
        $ut->createTimer("total",0);
        $cache = new stdClass();
        $cache->t = milliseconds();
        $cache->last_block = new stdClass();
        $cache->last_block->number = -1;
        $cache->last_block->hash = "";

        // last db block number and hash
        $ut->createTimer("db_getLastBlocks(1)",1);
        $db_block = db_getLastBlocks(1);
        $ut->stopTimer("db_getLastBlocks(1)",null);
        if (count($db_block) > 0){
            // only can create cache if any block processed
            $cache->last_block->number = $db_block[0]->block_ix;
            $cache->last_block->hash = $db_block[0]->_id;
            $cache->average = new stdClass();
            $cache->average->pow_reward = splitFloat(@cmdec(0), $precision, $precision);
            $cache->average->block_reward = splitFloat(@cmdec(0), $precision, $precision);

            $cache->total = new stdClass();
            $cache->total->blocks = 0;
            $cache->pow_algos = array();   // multi-algo chains only; see settings["pow_algos"]
            $cache->difficulty_bands = array();  // chains that step difficulty; see settings["difficulty_bands"]
            $cache->pools = array();       // [{tag, blocks, coins}], newest-24h, unresolved
            $cache->total->pow_reward = splitFloat(@cmdec(0), $precision, $precision);
            $cache->total->block_reward = splitFloat(@cmdec(0), $precision, $precision);

            $cache->hashrate = new stdClass();
            $hr = getNetworkHashrate();
            $cache->hashrate->value = splitFloat($hr->value,3,3);
            $cache->hashrate->dimension = $hr->dimension;
            ui_CacheAlgoRows($cache->hashrate, $hr);

            $cache->difficulty = new stdClass();
            $diff = getDifficulty();
            $cache->difficulty->value = splitFloat($diff->value,3,3);
            $cache->difficulty->dimension = $diff->dimension;
            ui_CacheAlgoRows($cache->difficulty, $diff);

            $etime = $db_block[0]->block_time_sec;
             
            $ut->createTimer("db_getBlocksByTimeRange(-86400,t,t,t)",1);
            $blocks = db_getBlocksByTimeRange($etime-86400, $etime, true, true, true);
            $ut->stopTimer("db_getBlocksByTimeRange(-86400,t,t,t)");
            if (count($blocks)>0){
                $cache->total->blocks = count($blocks);
                // last block metrics
                $cache->last_block->pow_reward = splitFloat(@cmdec($blocks[0]->pow_reward), $precision, $precision); //lmr
                $cache->last_block->block_reward = splitFloat(@cmdec($blocks[0]->block_reward), $precision, $precision); //lbr

                //$block_count = count($blocks);
                //$avg_pow_reward = @cdec(0); // average mining reward

                $ut->createTimer('calculateDistribution',1);
                $ut->createTimer('db_getAddressTags()',2);

                $blocks_reward_total = @cdec(0);
                $blocks_reward_pow = @cdec(0);
                //$tags = array(); // temp associative array "address" => { "tags => ['string'], "alias" => 'string'} ?
                $miners = array(); // associative array "address =>{ "mined_blocks"=>int, "mined_coins"=>dec, tags => ['string'], "alias" => 'string'}
                /* Raw coinbase tags, counted as they come off the chain. The tag is
                   NOT resolved to a pool name here: the cache is rebuilt by the
                   loader, so baking names in would leave an edit on the Labels page
                   invisible until the next run. The mining page resolves at render,
                   and merges the tags that land on the same pool. */
                $pool_tags = array(); // "coinbase tag" => { "blocks"=>int, "coins"=>dec }
                $algo_blocks = array(); // "algorithm name" => blocks mined with it in the window
                $bands = ui_GetDifficultyBands();   // empty for every chain that configures none
                $band_blocks_24h = array(); // "band name" => blocks found in that band in the window
                $reward_per_block = new stdClass();
                $reward_per_block->pow = array();
                $reward_per_block->pow_blocks = 0;
                $reward_per_block->non_pow = array();
                $reward_per_block->non_pow_blocks = 0;
                //$reward_per_block->labels = array();
                $champions = array(); // array of mining champions {"address" => amount}
                foreach ($blocks as $n=>$block){
                    /* Counted before anything that can `continue`, and for every block
                       regardless of type: the split is of the chain's last 24 h, not of
                       the blocks that happen to have a resolvable PoW winner. */
                    $b_algo = ui_GetBlockPowAlgo(
                        isset($block->block_version)  ? $block->block_version  : null,
                        isset($block->block_time_sec) ? $block->block_time_sec : null);
                    if (!is_null($b_algo)) {
                        if (!array_key_exists($b_algo, $algo_blocks)) { $algo_blocks[$b_algo] = 0; }
                        $algo_blocks[$b_algo]++;
                    }

                    /* Counted here for the same reason, and read from the block's
                       own difficulty rather than from its distance to $blocks[$n-1]:
                       see ui_GetDifficultyBands() for why the gap is the wrong
                       signal even though it is the one these chains advertise. */
                    if (count($bands) > 0) {
                        $b_band = ui_GetBlockDifficultyBand(
                            isset($block->difficulty) ? $block->difficulty : null);
                        if (!is_null($b_band)) {
                            if (!array_key_exists($b_band, $band_blocks_24h)) { $band_blocks_24h[$b_band] = 0; }
                            $band_blocks_24h[$b_band]++;
                        }
                    }

                    $blocks_reward_total += @cdec($block->block_reward);
                    if($block->type == 'PoW'){ 
                        $reward_per_block->pow_blocks += 1;
                        $blocks_reward_pow += @cdec($block->pow_reward);
                        $reward_per_block->pow[$block->block_ix] = @cmdec($block->block_reward);

                        /* Before the `continue`, for the same reason the algo split
                           is: a pool that pays to an address the loader could not
                           resolve still mined the block. "" is kept as its own entry
                           so blocks with no tag show up as unattributed rather than
                           quietly shrinking the total. */
                        $ptag = (isset($block->coinbase_tag) && is_string($block->coinbase_tag))
                              ? $block->coinbase_tag : "";
                        if (!array_key_exists($ptag, $pool_tags)) {
                            $pool_tags[$ptag] = new stdClass();
                            $pool_tags[$ptag]->blocks = 0;
                            $pool_tags[$ptag]->coins  = @cdec(0);
                        }
                        $pool_tags[$ptag]->blocks++;
                        $pool_tags[$ptag]->coins += @cdec($block->pow_reward);

                        if (empty($block->pow_winner)){
                            continue;
                        }
                        if (array_key_exists($block->pow_winner, $champions)){
                            $champions[$block->pow_winner] += 1;
                        } else {
                            $champions[$block->pow_winner] = 1;
                        }

                        if (array_key_exists($block->pow_winner, $miners)){
                            $miners[$block->pow_winner]->mined_blocks++;
                            $miners[$block->pow_winner]->mined_coins += @cdec($block->pow_reward);
                        } else {
                            $miners[$block->pow_winner] = new stdClass();
                            $miners[$block->pow_winner]->mined_blocks = 1;
                            $miners[$block->pow_winner]->mined_coins = @cdec($block->pow_reward);
                            $miners[$block->pow_winner]->tags = array();
                            $miners[$block->pow_winner]->alias = "";
                            $miners[$block->pow_winner]->pool_tags = array();

                            $ut->continueTimer('db_getAddressTags()');
                            $grp = db_getAddressTags($block->pow_winner);
                            $ut->stopTimer('db_getAddressTags()');
                            if ($grp->has_tags && count($grp->group_tags) > 0) {
                                $miners[$block->pow_winner]->tags = $grp->group_tags;
                            }
                            if ($grp->has_alias){
                                $miners[$block->pow_winner]->alias = $grp->address_alias;
                            }                        
                        }
                        /* Which tags paid this address, and how often. A pool that
                           reuses one payout address gives one entry; an address that
                           several pools pay gives several, and the page shows the
                           one that mined most of the blocks. */
                        if (!array_key_exists($ptag, $miners[$block->pow_winner]->pool_tags)) {
                            $miners[$block->pow_winner]->pool_tags[$ptag] = 0;
                        }
                        $miners[$block->pow_winner]->pool_tags[$ptag]++;

                    } else {
                        $reward_per_block->non_pow_blocks += 1;
                        $reward_per_block->non_pow[$block->block_ix] = @cmdec($block->block_reward);
                    }
                }
                $cache->miners = $miners;
                $cache->reward_per_block = $reward_per_block;
                $cache->total->blocks_reward = splitFloat(@cmdec($blocks_reward_total), $precision, $precision);
                $cache->total->pow_reward = splitFloat(@cmdec($blocks_reward_pow), $precision, $precision);

                $cache->pow_algos = ui_BuildPowAlgoSplit($algo_blocks, $etime);

                /* The seven-day column is counted in the database; see
                   mongo_countBlocksByDifficultyBands() for why it is not a second
                   pass over documents fetched here. One round trip, and only for
                   a chain that configures bands at all. */
                $band_blocks_7d = array();
                if (count($bands) > 0) {
                    $ut->createTimer('db_countBlocksByDifficultyBands(-604800)',1);
                    $band_blocks_7d = db_countBlocksByDifficultyBands($etime-604800, $etime, $bands);
                    $ut->stopTimer('db_countBlocksByDifficultyBands(-604800)');
                }
                $cache->difficulty_bands = ui_BuildDifficultyBandSplit($band_blocks_24h, $band_blocks_7d);

                // average block reward
                if ($reward_per_block->pow_blocks > 0){
                    $cache->average->pow_reward = splitFloat(@cmdec($blocks_reward_pow/$reward_per_block->pow_blocks), $precision, $precision);
                    $cache->average->block_reward = splitFloat(@cmdec($blocks_reward_total/$reward_per_block->pow_blocks), $precision, $precision);
                }
                $ut->createTimer('sortChampions',1);
                arsort($champions);
                $ut->stopTimer('sortChampions');

                $cache->pie_chart = new stdClass;
                $cache->pie_chart->labels = array();
                $cache->pie_chart->values = array();
                if (count($champions)>0){
                    $n = count($champions);
                    if ($n>=9) {
                        $n = 9;
                    }
                    //$champions = array_slice($champions, 0, 9);
                    $i = 0;
                    $champion_blocks = 0;
                    foreach ($champions as $addr=>$blocks){
                        if (array_key_exists($addr, $cache->miners) && $cache->miners[$addr]->alias != ""){
                            array_push($cache->pie_chart->labels,$cache->miners[$addr]->alias);
                        } else {
                            array_push($cache->pie_chart->labels,$addr);
                        }
                        array_push($cache->pie_chart->values,$blocks);
                        $champion_blocks += $blocks;
                        $i++;
                        if ($i>=$n) {break;}
                    }

                    array_push($cache->pie_chart->labels, "Other");
                    array_push($cache->pie_chart->values, $reward_per_block->pow_blocks - $champion_blocks);
                    
                }   

                // convert mined coind to mdec
                $ut->createTimer('convertMinedCoins',1);
                foreach ($cache->miners as $addr => $miner){
                    $cache->miners[$addr]->mined_coins = splitFloat(@cmdec($miner->mined_coins), $precision, $precision);
                    /* A list, not a map. These keys are coinbase tags, and a tag
                       like "pool.rplant.xyz" carries dots, which cannot be a field
                       name in a stored document. Sorted so the page can read the
                       dominant tag off the front. */
                    $mt = array();
                    foreach ($miner->pool_tags as $t => $n) {
                        $e = new stdClass(); $e->tag = (string)$t; $e->blocks = (int)$n;
                        $mt[] = $e;
                    }
                    usort($mt, function ($a, $b) { return $b->blocks <=> $a->blocks ?: strcmp($a->tag, $b->tag); });
                    $cache->miners[$addr]->pool_tags = $mt;
                }
                /* Same reason: a list keyed by nothing, carrying the tag as a field.
                   Ordered by blocks so the page's table and chart need no sort. */
                $pl = array();
                foreach ($pool_tags as $t => $pt) {
                    $e = new stdClass();
                    $e->tag    = (string)$t;
                    $e->blocks = (int)$pt->blocks;
                    $e->coins  = splitFloat(@cmdec($pt->coins), $precision, $precision);
                    /* The split is for display and has been through a float; the
                       Decimal128 beside it is what anything summing these must
                       read. See docs/json-contract.md on splitFloat. */
                    $e->coins_dec = @cmdec($pt->coins);
                    $pl[] = $e;
                }
                usort($pl, function ($a, $b) { return $b->blocks <=> $a->blocks ?: strcmp($a->tag, $b->tag); });
                $cache->pools = $pl;
                $ut->stopTimer('convertMinedCoins');
            }

            $ut->createTimer('getChainMetricsAggregates(time(),168)',1);
            $cache->aggregates = getChainMetricsAggregates($etime,168);
            $ut->stopTimer('getChainMetricsAggregates(time(),168)');
        }
        // record current cache
        $ut->createTimer("db_recordMiningCache()",1);
        db_recordMiningCache($cache);
        $ut->stopTimer("db_recordMiningCache()");
        $ut->stopTimer("total");
        return $cache;
    }

    function ui_GetMiningData(){
        // get cache
        $data = null;
        $cache = db_getMiningCache();
        if (count($cache)>0){
            if (isset($cache[0]->data)){
                $data = $cache[0]->data;  
            }
        }

        $outdated = false;
        if ($data != null){
            // check chache is not outdated

            // // get last db block
            // $last_blocks = db_getLastBlocks(1);            

            // // check height if height and block hash are the same
            // if (count($last_blocks)>0){
            //     $last_block = $last_blocks[0];
            //     if ($last_block->block_ix> -1 && ($last_block->block_ix != $data->last_block->number || $last_block->_id != $data->last_block->hash)){
            //         $outdated = true;
            //     }
            // } 
            // if cache is older than 2 minutes, we consider it outdated
            if (isset($data->t) && is_numeric($data->t)&&milliseconds()-$data->t >= 120000){
                $outdated = true;
            }
        }

        if ($data != null && !$outdated){
            // if cache is ok - return it
            return $data;
            
        }

        // if outdated or no cache, create new cache and return it
        $data = ui_CreateMiningCache();
        return $data;
    }

    /**
     * Pre-compute the Gold Rush figures that come from our own records.
     *
     * The shadow aggregations read the synthetic slice of VOUTS, which keeps
     * growing for the whole length of the reward window, so the page must not
     * run them per request. Live daemon state (phase, reward pools) is cheap
     * and stays uncached in the page itself.
     *
     * No TimeTracker here on purpose: this can be rebuilt from the web page,
     * which does not load timeTracker.php. The loader times the whole call.
     */
    function ui_CreateGoldRushCache(){
        $cache = new stdClass();
        $cache->t = milliseconds();
        $cache->last_block = new stdClass();
        $cache->last_block->number = -1;
        $cache->last_block->hash = "";

        $db_block = db_getLastBlocks(1);
        if (count($db_block) > 0){
            $cache->last_block->number = $db_block[0]->block_ix;
            $cache->last_block->hash = $db_block[0]->_id;
        }

        // credited totals by channel. Amounts are stored as strings: Decimal
        // does not survive a BSON round-trip, and the page only formats them.
        $t = db_getShadowTotals();
        $cache->totals = new stdClass();
        $cache->totals->credited     = is_null($t) ? "0" : (string)$t->credited;
        $cache->totals->pow_credited = is_null($t) ? "0" : (string)$t->pow_credited;
        $cache->totals->pos_credited = is_null($t) ? "0" : (string)$t->pos_credited;
        $cache->totals->unspent      = is_null($t) ? "0" : (string)$t->unspent;
        $cache->totals->payout_count = is_null($t) ? 0   : (int)$t->payout_count;
        $cache->totals->pow_count    = is_null($t) ? 0   : (int)$t->pow_count;
        $cache->totals->pos_count    = is_null($t) ? 0   : (int)$t->pos_count;

        // top quantum recipients
        $cache->recipients = array();
        foreach (db_getShadowTopRecipients(10) as $r){
            $e = new stdClass();
            $e->_id    = $r->_id;
            $e->count  = (int)$r->count;
            $e->amount = (string)@cdec($r->amount);
            array_push($cache->recipients, $e);
        }

        // most recent payouts
        $cache->recent = array();
        foreach (db_getShadowRecentPayouts(25) as $p){
            $e = new stdClass();
            $e->block_ix    = (int)$p->block_ix;
            $e->address     = $p->address;
            $e->amount      = (string)@cdec($p->amount);
            $e->shadow_mode = isset($p->shadow_mode) ? $p->shadow_mode : "-";
            array_push($cache->recent, $e);
        }

        db_recordGoldRushCache($cache);
        return $cache;
    }

    function ui_GetGoldRushData(){
        // get cache
        $data = null;
        $cache = db_getGoldRushCache();
        if (count($cache)>0){
            if (isset($cache[0]->data)){
                $data = $cache[0]->data;
            }
        }

        $outdated = false;
        if ($data != null){
            // if cache is older than 2 minutes, we consider it outdated
            if (isset($data->t) && is_numeric($data->t)&&milliseconds()-$data->t >= 120000){
                $outdated = true;
            }
        }

        if ($data != null && !$outdated){
            // if cache is ok - return it
            return $data;
        }

        // if outdated or no cache, create new cache and return it
        $data = ui_CreateGoldRushCache();
        return $data;
    }


    function ui_CreateOverviewCache(){
        global $settings;
        $movements_overview_days = isset($settings["movements_overview_days"]) ? (int)$settings["movements_overview_days"] : 7;
        $precision = (int)$settings["default_precision"];
        $current_time = time();
        $start_time = $current_time - $movements_overview_days*86400;
        $ut = new TimeTracker();
        $ut->createTimer("total",0);
        $cache = new stdClass();
        $cache->t = milliseconds();
        $cache->last_block = new stdClass();
        $cache->last_block->number = -1;
        $cache->last_block->hash = "";

        // last db block number and hash
        $ut->createTimer("db_getLastBlocks(1)",1);
        $db_block = db_getLastBlocks(1);
        $ut->stopTimer("db_getLastBlocks(1)");
        if (count($db_block) > 0){
            // only can create cache if any block processed
            $cache->last_block->number = $db_block[0]->block_ix;
            $cache->last_block->hash = $db_block[0]->_id;

            $ut->createTimer("getAverageBlockSpacing",1);
            $cache->block_spacing = getAverageBlockSpacing(1440, time())->string;
            $ut->stopTimer("getAverageBlockSpacing");

            $ut->createTimer("db_getDbCoinSupply",1);
            $cache->coin_supply = db_getDbCoinSupply(); 
            $ut->stopTimer("db_getDbCoinSupply");
            // converting to mongodb decimal
            if (isset($cache->coin_supply->pow_supply)){
                $cache->coin_supply->pow_supply = @cmdec($cache->coin_supply->pow_supply);
            }
            if (isset($cache->coin_supply->pos_supply)){
                $cache->coin_supply->pos_supply = @cmdec($cache->coin_supply->pos_supply);
            }
            if (isset($cache->coin_supply->illegal_supply)){
                $cache->coin_supply->illegal_supply = @cmdec($cache->coin_supply->illegal_supply);
            }
            if (isset($cache->coin_supply->airdrop_supply)){
                $cache->coin_supply->airdrop_supply = @cmdec($cache->coin_supply->airdrop_supply);
            }
            if (isset($cache->coin_supply->coincirculation)){
                $cache->coin_supply->coincirculation = @cmdec($cache->coin_supply->coincirculation);
            }
            if (isset($cache->coin_supply->moneysupply)){
                $cache->coin_supply->moneysupply = @cmdec($cache->coin_supply->moneysupply);
            }
            if (isset($cache->coin_supply->burned)){
                $cache->coin_supply->burned = @cmdec($cache->coin_supply->burned);
            }
            if (isset($cache->coin_supply->zerocoinsupply)){
                $cache->coin_supply->zerocoinsupply = @cmdec($cache->coin_supply->zerocoinsupply);
            }
            if (isset($cache->coin_supply->shieldsupply)){
                $cache->coin_supply->shieldsupply = @cmdec($cache->coin_supply->shieldsupply);
            }
            if (isset($cache->coin_supply->creditpoolsupply)){
                $cache->coin_supply->creditpoolsupply = @cmdec($cache->coin_supply->creditpoolsupply);
            }

            $ut->createTimer("credit_pool_activity",1);
            $cache->credit_pool = new stdClass();
            $cache->credit_pool->address = "Credit Pool";
            $cache->credit_pool->from_time = $start_time;
            $cache->credit_pool->to_time = $current_time;
            $cp_totals = db_getAddressMovesInOutTotalsByTimeRange("Credit Pool", $start_time, $current_time);
            $cache->credit_pool->in = @cmdec($cp_totals->in);
            $cache->credit_pool->out = @cmdec($cp_totals->out);
            $ut->stopTimer("credit_pool_activity");

            $cache->hashrate = new stdClass();
            $ut->createTimer("getNetworkHashrate",1);
            $hr = getNetworkHashrate();
            $ut->stopTimer("getNetworkHashrate");
            $cache->hashrate->value = splitFloat($hr->value,3,3);
            $cache->hashrate->dimension = $hr->dimension;
            ui_CacheAlgoRows($cache->hashrate, $hr);

            $cache->difficulty = new stdClass();
            $ut->createTimer("getDifficulty",1);
            $diff = getDifficulty();
            $ut->stopTimer("getDifficulty");
            $cache->difficulty->value = splitFloat($diff->value,3,3);
            $cache->difficulty->dimension = $diff->dimension;
            ui_CacheAlgoRows($cache->difficulty, $diff);
            
            $cache->counts = new stdClass();
            if (isset($settings["show_pages"]["masternodes"]) && $settings["show_pages"]["masternodes"]){
                $ignore_cache = true;
                if (isset($settings["masternode_caching_enabled"]) && $settings["masternode_caching_enabled"]){$ignore_cache = false;}
                $ut->createTimer("ui_getMasternodeCount",1);
                $rpc_mnc = ui_getMasternodeCount($ignore_cache);
                $cache->counts->mn_total = $rpc_mnc->total;
                $cache->counts->mn_enabled = $rpc_mnc->enabled;
                $ut->stopTimer("ui_getMasternodeCount");
            } else {
                $cache->mempool = new stdClass();
                $ut->createTimer("ui_getMempoolInfo",1);
                $rpc_mp = ui_getMempoolInfo();
                $ut->stopTimer("ui_getMempoolInfo");
                $cache->mempool->size = $rpc_mp->size;
                $mp_bytes = normalizeSi($rpc_mp->bytes,3);
                $cache->mempool->bytes_string = fpp($mp_bytes->value,3)." ".$mp_bytes->dimension."Bytes";
            }

            $ut->createTimer("db_getDbCollectionStats('ADDRESSES')",1);
            $addresses_stats = db_getDbCollectionStats("ADDRESSES"); //db_getAddressCount();
            $ut->stopTimer("db_getDbCollectionStats('ADDRESSES')");
            $cache->counts->addresses = $addresses_stats["count"]??0;

            $ut->createTimer("db_getDbCollectionStats('ADDRESSGROUPS')",1);
            $addressgroups_stats = db_getDbCollectionStats("ADDRESSGROUPS");//db_getAddressGroupCount();
            $ut->stopTimer("db_getDbCollectionStats('ADDRESSGROUPS')");
            $cache->counts->addressgroups = $addressgroups_stats["count"]??0;

            $ut->createTimer("db_getDbCollectionStats('TXS')",1);
            $txs_stats = db_getDbCollectionStats("TXS"); // db_getTxCount();
            $ut->stopTimer("db_getDbCollectionStats('TXS')");
            $cache->counts->txs = $txs_stats["count"]??0;

            $ut->createTimer("db_getDbCollectionStats('VOUTS')",1);
            $vouts_stats = db_getDbCollectionStats("VOUTS"); // db_getVoutsCount();
            $ut->stopTimer("db_getDbCollectionStats('VOUTS')");
            $cache->counts->vouts = $vouts_stats["count"]??0;

            if ( isset($settings["show_pages"]["markets"]) && $settings["show_pages"]["markets"] ){
                $cache->market_data = new stdClass();
                $ut->createTimer("getLatestMarketsData()",1);
                $markets_data = getLatestMarketsData();
                $ut->stopTimer("getLatestMarketsData()");

                // update timestamp
                $cache->market_data->timestamp = $markets_data->timestamp;
                // capitalization
                $coin_circulation = @cdec($cache->coin_supply->coincirculation,$precision);

                $base_price_btc = isset($markets_data->avg_price) ? @cdec($markets_data->avg_price) : @cdec(0);
                $btc_usd_price = isset($markets_data->base_prices["USD"]) ? @cdec($markets_data->base_prices["USD"]) : @cdec(0);
                $btc_eur_price  = isset($markets_data->base_prices["EUR"]) ? @cdec($markets_data->base_prices["EUR"]) : @cdec(0);
                $cache->market_data->capitalization = new stdClass();
                // in BTC
                $cache->market_data->capitalization->in_btc = @cmdec($coin_circulation * $base_price_btc, $precision);
                // in USD
                $cache->market_data->capitalization->in_usd = @cmdec($coin_circulation *  $base_price_btc * $btc_usd_price, $precision);
                // in EUR
                $cache->market_data->capitalization->in_eur = @cmdec($coin_circulation * $base_price_btc * $btc_eur_price,  $precision);

                // BTC price
                $cache->market_data->base_prices = array();
                foreach ($markets_data->base_prices as $k=>$v){
                    $cache->market_data->base_prices[$k] = @cmdec($v);
                }
                // BTC price change
                $cache->market_data->base_changes = array();
                foreach ($markets_data->base_changes as $k=>$v){
                    $cache->market_data->base_changes[$k] = @cmdec($v);
                }

                // list of market metrics
                $cache->market_data->metrics = $markets_data->metrics ?? array();

                $cache->market_data->avg_prices = new stdClass(); 
                $cache->market_data->avg_prices->in_btc = @cmdec($markets_data->avg_price);
                $cache->market_data->avg_prices->in_usd = @cmdec($markets_data->avg_price * $btc_usd_price);
                $cache->market_data->avg_prices->in_eur = @cmdec($markets_data->avg_price * $btc_eur_price);

                $cache->market_data->avg_percent_change = @cmdec($markets_data->avg_percent_change);
            }

            $cache->top_days = $movements_overview_days;
            $start_time = $current_time - $movements_overview_days*86400;
            // top spenting movements
            $ut->createTimer("db_getTopAddressMovesByTimeRange(..,5,t,t,t,f,t)",1);
            $top_sam = db_getTopAddressMovesByTimeRange($start_time,  $current_time, 5, true, true, true, false, true);
            $ut->stopTimer("db_getTopAddressMovesByTimeRange(..,5,t,t,t,f,t)");

            $ut->createTimer("db_getAddressTags()",1);
            foreach ($top_sam as $n=>$am){
                $ut->continueTimer("db_getAddressTags()");
                $at = db_getAddressTags($am->address);
                $ut->stopTimer("db_getAddressTags()");
                if ($at->has_alias || $at->has_tags){
                    if ($at->has_alias && !empty($at->address_alias)){
                        $am->address_alias = $at->address_alias;
                    }            
                    if (isset($at->group_tags) && count($at->group_tags) > 0){
                        $am->tags = $at->group_tags;
                    }
                    $top_sam[$n] = $am;
                }
            }
            $cache->top_spent = $top_sam;
                            
            // top receiving movements
            $ut->createTimer("db_getTopAddressMovesByTimeRange(..,5,f,t,t,f,t)",1);
            $top_ram = db_getTopAddressMovesByTimeRange($start_time, $current_time, 5, false, true, true, false, true);
            $ut->stopTimer("db_getTopAddressMovesByTimeRange(..,5,f,t,t,f,t)");

            foreach ($top_ram as $n=>$am){
                $ut->continueTimer("db_getAddressTags()");
                $at = db_getAddressTags($am->address);
                $ut->stopTimer("db_getAddressTags()");
                if ($at->has_alias || $at->has_tags){
                    if ($at->has_alias && !empty($at->address_alias)){
                        $am->address_alias = $at->address_alias;
                    }            
                    if (isset($at->group_tags) && count($at->group_tags) > 0){
                        $am->tags = $at->group_tags;
                    }
                    $top_ram[$n] = $am;
                }
            }
            $cache->top_received = $top_ram;
        }
        // record current cache
        $ut->createTimer("db_recordOverviewCache()",1);
        db_recordOverviewCache($cache);
        $ut->stopTimer("db_recordOverviewCache()");
        $ut->stopTimer("total");
        //var_dump($ut->getCollection());
        return $cache;
    }

    function ui_GetOverviewData(){
        // get cache
        $data = null;
        $cache = db_getOverviewCache();
        if (count($cache)>0){
            if (isset($cache[0]->data)){
                $data = $cache[0]->data;  
            }
        }

        $outdated = false;
        if ($data != null){
            // check chache is not outdated

            // // get last db block
            // $last_blocks = db_getLastBlocks(1);            

            // // check height if height and block hash are the same
            // if (count($last_blocks)>0){
            //     $last_block = $last_blocks[0];
            //     if ($last_block->block_ix> -1 && ($last_block->block_ix != $data->last_block->number || $last_block->_id != $data->last_block->hash)){
            //         $outdated = true;
            //     }
            // } 
            // if cache is older than 2 minutes, we consider it outdated
            if (isset($data->t) && is_numeric($data->t)&&milliseconds()-$data->t >= 120000){
                $outdated = true;
            }
        }

        if ($data != null && !$outdated){
            // if cache is ok - return it
            return $data;
            
        }

        // if outdated or no cache, create new cache and return it
        $data = ui_CreateOverviewCache();
        return $data;
    }

    /**
     * Normalised "site_notice" settings, or null when no notice is configured.
     *
     * Read by both surfaces that can show one: the bar above the content
     * (public/includes/layout_notice.php) and the hint inside the search not-found
     * modal (public/includes/layout_footer_shared.php). Shared so the validation
     * happens once - a "level" that is not one of the three known suffixes can never
     * reach a class name, and an "href" that is not plainly http(s) is dropped rather
     * than rendered, even though both values come from the operator's own settings.
     *
     * @return array|null keys: level, text, href, link_text, search_hint
     */
    function ui_siteNotice(){
        global $settings;

        $sn = (isset($settings["site_notice"]) && is_array($settings["site_notice"]))
            ? $settings["site_notice"]
            : null;
        if (!$sn || empty($sn["enabled"])) { return null; }

        $level = isset($sn["level"]) ? strtolower(trim($sn["level"])) : "warning";
        if (!in_array($level, ["danger", "warning", "info"], true)) { $level = "warning"; }

        $href = isset($sn["href"]) ? trim($sn["href"]) : "";
        if ($href !== "" && !preg_match('#^https?://#i', $href)) { $href = ""; }

        return [
            "level"       => $level,
            "text"        => isset($sn["text"]) ? trim($sn["text"]) : "",
            "href"        => $href,
            "link_text"   => (isset($sn["link_text"]) && trim($sn["link_text"]) !== "")
                           ? trim($sn["link_text"]) : "Read more",
            "search_hint" => isset($sn["search_hint"]) ? trim($sn["search_hint"]) : "",
        ];
    }

?>
