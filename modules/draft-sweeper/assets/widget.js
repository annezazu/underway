(function ($) {
  'use strict';

  function swapInside($widget, html) {
    $widget.find('.inside').html(html);
  }

  function refresh($widget) {
    return $.post(DraftSweeper.ajaxUrl, {
      action: 'draft_sweeper_refresh',
      nonce: DraftSweeper.nonce,
    }).done(function (resp) {
      if (resp && resp.success) {
        swapInside($widget, resp.data.html);
      }
    });
  }

  // A hidden or collapsed widget renders a placeholder instead of its
  // drafts. Core fires postbox-toggled when the box is expanded or shown
  // through Screen Options; load the widget the first time it's visible.
  $(document).on('postbox-toggled', function (e, postbox) {
    var $widget = $(postbox);
    if (! $widget.is('#draft_sweeper_widget') || $widget.hasClass('closed') || ! $widget.is(':visible')) return;
    var $inside = $widget.find('.inside');
    if (! $inside.find('.ds-lazy').length || $inside.attr('aria-busy') === 'true') return;
    $inside.attr('aria-busy', 'true');
    refresh($widget).always(function () {
      $inside.removeAttr('aria-busy');
    });
  });

  $(document).on('click', '#draft_sweeper_widget .ds-ai-toggle__form-toggle, #draft_sweeper_widget .ds-ai-toggle__label', function (e) {
    e.preventDefault();
    var $btn = $(this).hasClass('ds-ai-toggle__form-toggle')
      ? $(this)
      : $(this).siblings('.ds-ai-toggle__form-toggle');
    if (! $btn.length) return;

    var next = $btn.attr('aria-checked') !== 'true';
    var $wrap = $btn.closest('.ds-ai-toggle');
    var $tooltip = $wrap.find('.ds-ai-toggle__tooltip');
    var $body = $btn.closest('.ds-widget').find('.ds-body-wrap');

    $btn.toggleClass('is-checked', next).attr('aria-checked', next ? 'true' : 'false').addClass('is-saving');
    if ($tooltip.length) {
      $tooltip.text(next ? $tooltip.data('on') : $tooltip.data('off'));
    }

    $.post(DraftSweeper.ajaxUrl, {
      action: 'draft_sweeper_toggle_ai',
      nonce: DraftSweeper.nonce,
      enabled: next ? '1' : '0',
    }).done(function (resp) {
      $btn.removeClass('is-saving');
      if (resp && resp.success && resp.data && typeof resp.data.html === 'string') {
        $body.html(resp.data.html);
        return;
      }
      $btn.toggleClass('is-checked', !next).attr('aria-checked', next ? 'false' : 'true');
      if ($tooltip.length) {
        $tooltip.text(next ? $tooltip.data('off') : $tooltip.data('on'));
      }
    }).fail(function () {
      $btn.removeClass('is-saving').toggleClass('is-checked', !next).attr('aria-checked', next ? 'false' : 'true');
      if ($tooltip.length) {
        $tooltip.text(next ? $tooltip.data('off') : $tooltip.data('on'));
      }
    });
  });

  $(document).on('click', '#draft_sweeper_widget .ds-dismiss', function (e) {
    e.preventDefault();
    var $item = $(this).closest('.ds-item');
    var postId = $item.data('id');
    var $widget = $('#draft_sweeper_widget');
    $item.addClass('is-dismissing');
    $.post(DraftSweeper.ajaxUrl, {
      action: 'draft_sweeper_dismiss',
      nonce: DraftSweeper.nonce,
      post_id: postId,
    }).done(function (resp) {
      // The dismiss response carries the refreshed widget; only fall back
      // to a separate refresh request when it doesn't.
      if (resp && resp.data && resp.data.html) {
        swapInside($widget, resp.data.html);
        return;
      }
      refresh($widget);
    }).fail(function () {
      $item.removeClass('is-dismissing');
    });
  });
})(jQuery);
