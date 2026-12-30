/**
 * Turns the long competition form into steps. Fields are only moved around
 * inside the same <form>, so what is submitted does not change. Without
 * JavaScript the original single page is shown.
 */
(function ($) {
  "use strict";

  $(function () {
    var $form = $('input[name="raffle_form_submit"]').closest("form");
    var $body = $form.find("#post-body-content");
    if (!$body.length || typeof raffleSteps === "undefined") return;

    var t = raffleSteps.i18n;
    var keys = ["prize", "tickets", "draw", "rules", "publish"];

    // Single rows that belong on a different step from the box they sit in.
    var rows = {
      prize: ["jackpot_type", "jackpot_percent", "enable_cash_alternative", "cash_alternative_amount"],
      tickets: ["ticket_price", "total_tickets", "packages", "ticket_selection", "ticket_numbering",
        "ticket_start_number", "ticket_prefix", "max_tickets_per_user"],
      draw: ["draw_type", "live_draw_url", "start_date", "draw_date"],
      publish: ["status"]
    };
    // Whole boxes, recognised by something inside them.
    var boxes = [
      ["prize", '[name="title"], [name="multi_winner"], [name="charity_mode"], #add-instant-win-btn, .wpr-form-extra'],
      ["tickets", '[name="allow_referrals"]'],
      ["draw", '[name="min_tickets"], [name="draw_video_url"], [name="draw_type"]'],
      ["rules", '[name="enable_question"], [name="allow_free_entry"], [name="geo_restricted"]'],
      ["publish", '[name="enable_consolation_coupon"], #save-template-btn']
    ];

    var $actions = $body.find('button[type="submit"]').last().parent();
    var $boxes = $body.children(".postbox");
    var panels = {};

    var $nav = $('<ol class="wpr-steps"></ol>');
    var $main = $('<div class="wpr-steps-main"></div>');
    keys.forEach(function (key, i) {
      $('<li></li>')
        .append($('<button type="button" class="wpr-step"></button>')
          .attr("data-step", i)
          .append($("<b></b>").text(i + 1), $("<span></span>").text(t[key])))
        .appendTo($nav);
      panels[key] = $('<section class="wpr-step-panel"></section>').attr({ "data-key": key, "aria-label": t[key] }).appendTo($main);
    });

    // Move individual rows first, while their boxes are still where we found them.
    Object.keys(rows).forEach(function (key) {
      var $tbody = $();
      rows[key].forEach(function (name) {
        var $row = $body.find('[name="' + name + '"]').first().closest("tr");
        if (!$row.length) return;
        if (!$tbody.length) {
          var $card = $('<div class="postbox"><div class="postbox-header"><h2 class="hndle"></h2></div>' +
            '<div class="inside"><table class="form-table" role="presentation"><tbody></tbody></table></div></div>');
          $card.find("h2").text(t[key + "Card"]);
          panels[key].append($card);
          $tbody = $card.find("tbody");
        }
        $tbody.append($row);
      });
    });

    $boxes.each(function () {
      var $box = $(this);
      if (!$box.find(".inside tr, .inside input, .inside button").length) { $box.hide(); }
      var key = "publish";
      for (var i = 0; i < boxes.length; i++) {
        if ($box.find(boxes[i][1]).length) { key = boxes[i][0]; break; }
      }
      // The main details box leads its step.
      if ($box.find('[name="title"]').length) { panels[key].prepend($box); } else { panels[key].append($box); }
    });

    var $back = $('<button type="button" class="button button-large"></button>').text(t.back);
    var $next = $('<button type="button" class="button button-large"></button>').text(t.next);
    var $all = $('<button type="button" class="button-link wpr-steps-all" aria-pressed="false"></button>');
    var $preview = $('<aside class="wpr-ui-card wpr-preview" aria-live="polite"><h2></h2><p class="wpr-preview-title"></p><dl></dl><ul></ul></aside>');
    $preview.find("h2").text(t.preview);

    $actions.addClass("wpr-steps-actions").prepend($back, $next).append($all);
    var $layout = $('<div class="wpr-steps-layout"></div>').append($main, $preview);
    $body.prepend($nav, $layout);
    $main.append($actions);

    var current = 0;
    var showAll = false;
    try { showAll = window.localStorage.getItem("wprFormShowAll") === "1"; } catch (e) {}

    function show(i) {
      current = Math.max(0, Math.min(keys.length - 1, i));
      keys.forEach(function (key, n) { panels[key].prop("hidden", !showAll && n !== current); });
      $nav.prop("hidden", showAll);
      $nav.find(".wpr-step").removeAttr("aria-current").eq(current).attr("aria-current", "step");
      $back.prop("hidden", showAll || current === 0);
      $next.prop("hidden", showAll || current === keys.length - 1);
      $all.text(showAll ? t.showSteps : t.showAll).attr("aria-pressed", showAll);
    }

    function stepOf(el) {
      return keys.indexOf($(el).closest(".wpr-step-panel").attr("data-key"));
    }

    function val(name) {
      return ($form.find('[name="' + name + '"]').val() || "").toString().trim();
    }

    function money(n) {
      return raffleSteps.curSym + n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function preview() {
      var price = parseFloat(val("ticket_price")) || 0;
      var tickets = parseInt(val("total_tickets"), 10) || 0;
      var draw = val("draw_date");
      $preview.find(".wpr-preview-title").text(val("title") || t.untitled);
      var $dl = $preview.find("dl").empty();
      [[t.price, price ? money(price) : "—"],
       [t.tickets, tickets ? tickets.toLocaleString() : "—"],
       [t.maxSales, price && tickets ? money(price * tickets) : "—"],
       [t.drawDate, draw ? new Date(draw).toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" }) : "—"]
      ].forEach(function (pair) { $dl.append($("<dt></dt>").text(pair[0]), $("<dd></dd>").text(pair[1])); });

      var warnings = [];
      if (!val("title")) warnings.push(t.needTitle);
      if (!price && val("allow_free_entry") !== "1") warnings.push(t.needPrice);
      if (!tickets) warnings.push(t.needTickets);
      if (draw && new Date(draw).getTime() < Date.now() && val("status") === "active") warnings.push(t.pastDraw);
      if (val("allow_free_entry") === "0") warnings.push(t.noFreeEntry);
      var $ul = $preview.find("ul").empty();
      (warnings.length ? warnings : [t.ready]).forEach(function (w) {
        $("<li></li>").text(w).toggleClass("is-ready", !warnings.length).appendTo($ul);
      });
    }

    $nav.on("click", ".wpr-step", function () { show(parseInt($(this).attr("data-step"), 10)); });
    $back.on("click", function () { show(current - 1); });
    $next.on("click", function () { show(current + 1); });
    $all.on("click", function () {
      showAll = !showAll;
      try { window.localStorage.setItem("wprFormShowAll", showAll ? "1" : "0"); } catch (e) {}
      show(current);
    });
    $form.on("input change", preview);

    // The browser cannot point at a field on a hidden step, so open that step first.
    var opening = false;
    $form[0].addEventListener("invalid", function (e) {
      if (opening) return;
      var i = stepOf(e.target);
      if (i < 0) return;
      opening = true;
      show(i);
      setTimeout(function () { opening = false; e.target.reportValidity(); }, 0);
    }, true);

    var $bad = $form.find(".rs-field-error, .rs-inline-error").first();
    show($bad.length ? stepOf($bad[0]) : 0);
    preview();
  });
})(jQuery);
