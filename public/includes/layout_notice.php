<?php
/*
 * Site-wide notice bar.
 *
 * Shared layout partial, included by header.php immediately after the navbar and
 * before the page's own <main>. Not reachable on its own - see includes/.htaccess.
 *
 * Driven entirely by the "site_notice" settings block, so raising a notice, changing
 * its wording or pointing it somewhere else is a settings edit rather than a deploy.
 * That matters for the case this was written for: an operator who needs to warn
 * visitors today, about something whose wording may have to change tomorrow.
 *
 * Deliberately server-rendered, with no script and no dismiss button. A warning a
 * visitor can close is one the next page view has to make again, and the situations
 * this exists for - a chain split, a deprecation, a planned outage - are the ones a
 * visitor most needs to see on whatever page they happened to land on.
 *
 * The admin console does not include this file. Its header-admin.php is a separate
 * scaffold and an operator looking at their own console is not the audience.
 *
 * Reads ui_siteNotice() in lib/explorerUi.php, which validates the settings block and
 * is shared with the search not-found hint in layout_footer_shared.php. Emits nothing
 * whatsoever when disabled, which is what keeps the sibling CSS rule in sidenav.css
 * from handing <main> the smaller top offset.
 */

  $sn = ui_siteNotice();

  if ($sn && $sn["text"] !== "") :
?>
  <div class="site-notice site-notice-<?php echo $sn["level"]; ?>" role="alert">
    <div class="site-notice-inner">
      <span class="site-notice-icon" aria-hidden="true"><i class="fas fa-exclamation-triangle"></i></span>
      <?php /* The link lives inside the text span, not beside it. As a flex sibling it
         became its own column: pinned to the top right by align-items, while the
         sentence wrapped underneath it. Inline, it reads as the end of the sentence,
         which is also how the hint in layout_footer_shared.php renders it. */ ?>
      <span class="site-notice-text"><?php echo htmlspecialchars($sn["text"], ENT_QUOTES, "UTF-8"); ?><?php if ($sn["href"] !== "") : ?> <a class="site-notice-link" href="<?php echo htmlspecialchars($sn["href"], ENT_QUOTES, "UTF-8"); ?>" rel="noopener noreferrer"><?php echo htmlspecialchars($sn["link_text"], ENT_QUOTES, "UTF-8"); ?></a><?php endif; ?></span>
    </div>
  </div>
<?php endif; ?>
