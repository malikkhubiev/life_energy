/* Metrika goals for quiz funnel (energy-7-v2) */
(function (global) {
  var YM = 114593555;

  function isProdHost() {
    try {
      var h = (location.hostname || '').toLowerCase();
      return h === 'malik-khubiev.ru' || h === 'www.malik-khubiev.ru';
    } catch (e) {
      return false;
    }
  }

  function shouldCount() {
    if (!isProdHost()) return false;
    try {
      var qs = new URLSearchParams(location.search);
      if (qs.get('noconvert') === '1' || qs.get('test') === '1') return false;
    } catch (e2) {}
    return true;
  }

  function ymGoal(name, price) {
    if (!shouldCount()) return;
    if (typeof ym !== 'function') return;
    var params = price != null ? { order_price: price, currency: 'RUB' } : undefined;
    try {
      ym(YM, 'reachGoal', name, params);
    } catch (e3) {}
  }

  function getClientID() {
    return new Promise(function (resolve) {
      if (typeof ym !== 'function') return resolve('');
      try {
        ym(YM, 'getClientID', function (id) {
          resolve(id || '');
        });
      } catch (e4) {
        resolve('');
      }
      setTimeout(function () {
        resolve('');
      }, 1200);
    });
  }

  function whenAnalytics(fn) {
    if (typeof fn !== 'function') return;
    if (global.SiteConsent && typeof global.SiteConsent.whenAnalytics === 'function') {
      global.SiteConsent.whenAnalytics(fn);
      return;
    }
  }

  /** Wait briefly for client id if analytics already allowed; never block UX long. */
  function clientIdOrEmpty(timeoutMs) {
    var ms = typeof timeoutMs === 'number' ? timeoutMs : 900;
    return new Promise(function (resolve) {
      var done = false;
      function finish(v) {
        if (done) return;
        done = true;
        resolve(v || '');
      }
      setTimeout(function () {
        finish('');
      }, ms);
      whenAnalytics(function () {
        getClientID().then(finish);
      });
    });
  }

  global.QuizMetrika = {
    YM: YM,
    ymGoal: ymGoal,
    getClientID: getClientID,
    whenAnalytics: whenAnalytics,
    clientIdOrEmpty: clientIdOrEmpty,
    shouldCount: shouldCount,
  };
})(window);
