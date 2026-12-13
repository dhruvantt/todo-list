/* Daily Planner front end. Requires jQuery 3.7 and api.php in the same folder. */
(function ($) {
  'use strict';

  var API = 'api.php';
  var $taskList = $('#task-list');

  var state = {
    selected: '',   // YYYY-MM-DD of the chosen day
    viewYear: 0,    // month shown in the calendar
    viewMonth: 0,   // 0-based
    open: {}        // date -> number of open tasks
  };

  /* ---------- Date helpers (local time only) ---------- */

  function pad(n) {
    return (n < 10 ? '0' : '') + n;
  }

  function iso(y, m, d) {
    return y + '-' + pad(m + 1) + '-' + pad(d);
  }

  function isoOf(date) {
    return iso(date.getFullYear(), date.getMonth(), date.getDate());
  }

  function todayISO() {
    return isoOf(new Date());
  }

  function parseISO(s) {
    var p = s.split('-');
    return new Date(+p[0], +p[1] - 1, +p[2]);
  }

  /** The 42 dates shown in the calendar grid, starting on a Sunday. */
  function gridDates() {
    var first = new Date(state.viewYear, state.viewMonth, 1);
    var out = [];
    for (var i = 0; i < 42; i++) {
      out.push(isoOf(new Date(state.viewYear, state.viewMonth, 1 - first.getDay() + i)));
    }
    return out;
  }

  /* ---------- Errors and API calls ---------- */

  function showError(msg) {
    $('#error').text(msg).prop('hidden', false);
  }

  function clearError() {
    $('#error').text('').prop('hidden', true);
  }

  function call(action, method, data) {
    clearError();
    return $.ajax({
      url: API + '?action=' + encodeURIComponent(action),
      method: method,
      data: data || {},
      dataType: 'json',
      cache: false
    }).fail(function (xhr) {
      var msg = xhr.responseJSON && xhr.responseJSON.error;
      showError(msg || 'Request failed (HTTP ' + xhr.status + '). Is Apache and MySQL running?');
    });
  }

  function idOf(el) {
    return $(el).closest('li').attr('data-id');
  }

  /* ---------- Loading and rendering ---------- */

  function loadTasks() {
    var day = state.selected;
    return call('list', 'GET', { date: day }).done(function (res) {
      if (day !== state.selected) return; // user moved on; ignore stale reply
      renderTasks(res.tasks);
    });
  }

  function loadSummary() {
    var dates = gridDates();
    var from = dates[0];
    var to = dates[dates.length - 1];
    return call('summary', 'GET', { from: from, to: to }).done(function (res) {
      if (from !== gridDates()[0]) return; // calendar moved on; ignore stale reply
      state.open = {};
      $.each(res.days, function (i, d) {
        state.open[d.date] = d.open;
      });
      renderCalendar();
    });
  }

  function renderCalendar() {
    var today = todayISO();
    var $grid = $('#cal-grid').empty();

    $('#cal-title').text(
      new Date(state.viewYear, state.viewMonth, 1)
        .toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
    );

    $.each(gridDates(), function (i, date) {
      var d = parseISO(date);
      var $day = $('<button type="button" class="day"></button>')
        .attr('data-date', date)
        .text(String(d.getDate()));

      if (d.getMonth() !== state.viewMonth) $day.addClass('muted');
      if (date === today) $day.addClass('today');
      if (date === state.selected) $day.addClass('selected');
      if (state.open[date] > 0) {
        $day.attr('title', state.open[date] + ' open').append('<span class="dot"></span>');
      }
      $grid.append($day);
    });
  }

  function renderDayHeader() {
    $('#day-title').text(
      parseISO(state.selected).toLocaleDateString(undefined, {
        weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'
      })
    );
  }

  function renderTasks(tasks) {
    var done = 0;
    $taskList.empty();

    $.each(tasks, function (i, t) {
      if (t.is_done) done++;
      $taskList.append(buildItem(t));
    });

    $('#empty').prop('hidden', tasks.length > 0);
    $('#day-summary').text(tasks.length ? done + ' of ' + tasks.length + ' done' : '');
  }

  function buildItem(t) {
    var $li = $('<li class="task"></li>')
      .attr('data-id', t.id)
      .toggleClass('done', !!t.is_done);

    var $check = $('<input type="checkbox" class="toggle">')
      .prop('checked', !!t.is_done)
      .attr('aria-label', 'Mark as done');

    var $body = $('<div class="task-body" title="Double-click to edit"></div>')
      .append($('<span class="task-title"></span>').text(t.title));

    if (t.task_time) {
      $body.append($('<span class="task-time"></span>').text(t.task_time));
    }

    var $actions = $('<div class="task-actions"></div>').append(
      $('<button type="button" class="btn-link act-edit">Edit</button>'),
      $('<button type="button" class="btn-link act-next">Next day &rarr;</button>'),
      $('<button type="button" class="btn-icon act-delete" aria-label="Delete task">&times;</button>')
    );

    return $li.append($check, $body, $actions);
  }

  function startEdit($li) {
    if ($li.hasClass('editing')) return;

    var title = $li.find('.task-title').text();
    var time = $li.find('.task-time').text();

    $li.addClass('editing').empty().append(
      $('<form class="edit-form"></form>').append(
        $('<input type="text" class="edit-title" maxlength="255" required aria-label="Task title">').val(title),
        $('<input type="time" class="edit-time" aria-label="Time (optional)">').val(time),
        $('<div class="edit-buttons"></div>').append(
          $('<button type="button" class="btn-link act-cancel">Cancel</button>'),
          $('<button type="submit" class="btn-primary">Save</button>')
        )
      )
    );

    $li.find('.edit-title').trigger('focus');
  }

  /* ---------- Actions ---------- */

  function refresh() {
    renderDayHeader();
    renderCalendar();
    loadTasks();
    loadSummary();
  }

  function selectDate(date) {
    var d = parseISO(date);
    state.selected = date;
    state.viewYear = d.getFullYear();
    state.viewMonth = d.getMonth();
    refresh();
  }

  function shiftMonth(delta) {
    var d = new Date(state.viewYear, state.viewMonth + delta, 1);
    state.viewYear = d.getFullYear();
    state.viewMonth = d.getMonth();
    renderCalendar();
    loadSummary();
  }

  /* ---------- Event handlers ---------- */

  $('#prev-month').on('click', function () { shiftMonth(-1); });
  $('#next-month').on('click', function () { shiftMonth(1); });
  $('#go-today').on('click', function () { selectDate(todayISO()); });

  $('#cal-grid').on('click', '.day', function () {
    selectDate($(this).attr('data-date'));
  });

  $('#add-form').on('submit', function (e) {
    e.preventDefault();
    var title = ($('#new-title').val() || '').trim();
    if (!title) {
      showError('Please enter a task title.');
      return;
    }
    call('add', 'POST', {
      title: title,
      task_date: state.selected,
      task_time: $('#new-time').val()
    }).done(function () {
      $('#new-title').val('');
      $('#new-time').val('');
      refresh();
      $('#new-title').trigger('focus');
    });
  });

  $taskList.on('change', '.toggle', function () {
    call('toggle', 'POST', { id: idOf(this) }).done(refresh);
  });

  $taskList.on('click', '.act-next', function () {
    call('next_day', 'POST', { id: idOf(this) }).done(refresh);
  });

  $taskList.on('click', '.act-delete', function () {
    if (!window.confirm('Delete this task?')) return;
    call('delete', 'POST', { id: idOf(this) }).done(refresh);
  });

  $taskList.on('click', '.act-edit', function () {
    startEdit($(this).closest('li'));
  });

  $taskList.on('dblclick', '.task-body', function () {
    startEdit($(this).closest('li'));
  });

  $taskList.on('click', '.act-cancel', function () {
    loadTasks();
  });

  $taskList.on('submit', '.edit-form', function (e) {
    e.preventDefault();
    var $li = $(this).closest('li');
    var title = ($li.find('.edit-title').val() || '').trim();
    if (!title) {
      showError('Title cannot be empty.');
      return;
    }
    call('update', 'POST', {
      id: $li.attr('data-id'),
      title: title,
      task_time: $li.find('.edit-time').val()
    }).done(refresh);
  });

  /* ---------- Start ---------- */

  $(function () {
    selectDate(todayISO());
  });
})(jQuery);
