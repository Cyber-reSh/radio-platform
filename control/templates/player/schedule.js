/* Rückt die laufende Sendung weiter, ohne neu zu laden, und holt um Mitternacht den neuen Tag. */
(function () {
  var body = document.body
  var rows = Array.prototype.slice.call(document.querySelectorAll('li[data-start]'))
  // Gerechnet wird mit der Uhr des Servers, eine falsch gehende Uhr im Browser stört dann nicht.
  var ahead = Number(body.dataset.now) * 1000 - Date.now()
  var timer
  function update() {
    var now = (Date.now() + ahead) / 1000
    var change = Number(body.dataset.until)
    var running = null
    clearTimeout(timer)
    if (now >= change) {
      if (navigator.onLine === false) window.addEventListener('online', update, { once: true })
      else location.reload()
      return
    }
    rows.forEach(function (row) {
      var start = Number(row.dataset.start)
      var end = Number(row.dataset.end)
      if (start <= now && end > now) running = row
      if (start > now) change = Math.min(change, start)
      if (end > now) change = Math.min(change, end)
    })
    rows.forEach(function (row) {
      row.dataset.state = row === running ? 'now' : Number(row.dataset.end) <= now ? 'past' : 'next'
    })
    timer = setTimeout(update, (change - now) * 1000 + 20)
  }
  if (!body.dataset.until) return
  update()
  document.addEventListener('visibilitychange', update)
})()
