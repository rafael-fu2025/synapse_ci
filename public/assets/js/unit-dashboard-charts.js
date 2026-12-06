(function () {
  'use strict';

  function fallbackEscapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function calcNiceMax(peak) {
    if (peak <= 0) return 10;
    var rawStep = (peak * 1.25) / 5;
    var mag = Math.pow(10, Math.floor(Math.log10(rawStep)));
    var norm = rawStep / mag;
    var steps = mag < 10 ? [1, 2, 3, 4, 5, 6, 8, 10] : [1, 2, 2.5, 4, 5, 8, 10];
    var chosen = 10;
    for (var si = 0; si < steps.length; si++) {
      if (norm <= steps[si]) { chosen = steps[si]; break; }
    }
    return Math.max(5, Math.round(chosen * mag) * 5);
  }

  function formatInt(n) {
    return Number(n || 0).toLocaleString('en-US');
  }

  function mount(config) {
    var pageLoadHandler;
    var boot = function (root) {
      if (typeof config.onBoot === 'function') {
        config.onBoot(root);
      }
      var scope = root && typeof root.querySelector === 'function' ? root : document;
      var activityTarget = scope.querySelector(config.activitySelector);
      var donutTarget = config.donutSelector ? scope.querySelector(config.donutSelector) : null;
      if (!activityTarget || typeof ApexCharts === 'undefined' || typeof ChartTheme === 'undefined') return;
      if (activityTarget.dataset[config.boundKey] === 'true') return;
      activityTarget.dataset[config.boundKey] = 'true';
      document.removeEventListener('synapse:page-load', pageLoadHandler);

      var bindings = new AbortController();
      var stopped = false;
      var activeController = null;
      var counterRaf = 0;
      var requestToken = 0;

      var intakePanel = activityTarget.closest('[data-cdc-intake-panel]') || scope.querySelector('[data-cdc-intake-panel]');
      var intakeUrl = intakePanel ? (intakePanel.getAttribute('data-intake-url') || '') : '';
      var rangeSwitch = intakePanel ? intakePanel.querySelector('.cdc-range-switch') : null;
      var numericFont = getComputedStyle(document.body).getPropertyValue('--default-font').trim()
        || '"Nunito Sans", system-ui, sans-serif';

      var escapeHtml = typeof window.SynapseEscapeHtml === 'function'
        ? window.SynapseEscapeHtml
        : fallbackEscapeHtml;

      var state = Object.assign({}, config.initialState);
      var seriesCache = {};
      seriesCache[state.rangeKey] = state;

      var donutData = Array.isArray(config.donutData) ? config.donutData.slice() : [];
      var totalDonut = donutData.reduce(function (a, b) { return a + b; }, 0);
      if (totalDonut === 0 && Array.isArray(config.donutEmptyFallback)) {
        donutData = config.donutEmptyFallback.slice();
      }

      var reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

      var buildActivityOptions = function (t) {
        var rawSeries = Array.isArray(state.series) ? state.series.map(function (n) { return Number(n || 0); }) : [];
        var categories = Array.isArray(state.days) ? state.days.slice() : [];
        var avgVal = rawSeries.length
          ? rawSeries.reduce(function (sum, n) { return sum + n; }, 0) / rawSeries.length
          : 0;
        var peakVal = rawSeries.length ? Math.max.apply(null, rawSeries) : 0;
        var peakIndex = peakVal > 0 ? rawSeries.indexOf(peakVal) : -1;
        var denseSeries = rawSeries.length > 14;

        var dark = ChartTheme.isDark();
        var lineColor = dark ? '#f87171' : '#800000';
        var surfaceBg = dark ? '#151517' : '#ffffff';
        var gridColor = dark ? '#26262c' : '#e8ecf2';
        var axisColor = dark ? '#9ca3af' : '#64748b';
        var avgColor = dark ? '#71717a' : '#94a3b8';

        var discreteMarkers = peakIndex >= 0 ? [{
          seriesIndex: 0,
          dataPointIndex: peakIndex,
          fillColor: lineColor,
          strokeColor: surfaceBg,
          size: 6,
          strokeWidth: 2.5
        }] : [];
        var yMax = calcNiceMax(peakVal);
        var yAnnotations = avgVal > 0 ? [{
          y: Number(avgVal.toFixed(1)),
          borderColor: avgColor,
          strokeDashArray: 4,
          opacity: 0.85,
          label: {
            borderColor: dark ? '#2a2a30' : '#e3e6ec',
            borderRadius: 3,
            style: {
              color: axisColor,
              background: dark ? '#1b1b1f' : '#f8f9fb',
              fontSize: '10px',
              fontWeight: 700,
              fontFamily: numericFont,
              padding: { left: 6, right: 6, top: 2, bottom: 2 }
            },
            position: 'left',
            textAnchor: 'start',
            offsetX: 6,
            offsetY: -6,
            text: 'AVG ' + avgVal.toFixed(1)
          }
        }] : [];
        var pointAnnotations = (peakIndex >= 0 && categories[peakIndex] !== undefined) ? [{
          x: categories[peakIndex],
          y: peakVal,
          marker: { size: 0, strokeWidth: 0, fillColor: 'transparent', strokeColor: 'transparent' },
          label: {
            borderColor: lineColor,
            borderRadius: 3,
            offsetY: -10,
            style: {
              color: '#ffffff',
              background: '#800000',
              fontSize: '10px',
              fontWeight: 700,
              fontFamily: numericFont,
              padding: { left: 6, right: 6, top: 2, bottom: 2 }
            },
            text: 'PEAK ' + peakVal
          }
        }] : [];

        return ChartTheme.base(t, {
          chart: {
            id: config.activityChartId,
            type: 'area',
            height: 316,
            toolbar: { show: false },
            zoom: { enabled: false },
            sparkline: { enabled: false },
            animations: {
              enabled: !reducedMotion,
              easing: 'easeinout',
              speed: 520,
              animateGradually: { enabled: true, delay: 40 },
              dynamicAnimation: { enabled: !reducedMotion, speed: 520 }
            }
          },
          series: [{ name: config.seriesName, data: rawSeries }],
          colors: [lineColor],
          stroke: { curve: 'monotoneCubic', width: 2.5, lineCap: 'round' },
          fill: {
            type: 'gradient',
            gradient: {
              shadeIntensity: 0.4,
              opacityFrom: dark ? 0.22 : 0.16,
              opacityTo: 0.0,
              stops: [0, 92, 100]
            }
          },
          markers: {
            size: denseSeries ? 0 : 4,
            colors: [surfaceBg],
            strokeColors: [lineColor],
            strokeWidth: denseSeries ? 0 : 2.2,
            discrete: discreteMarkers,
            hover: { size: 6, sizeOffset: 2 }
          },
          grid: {
            borderColor: gridColor,
            strokeDashArray: 3,
            xaxis: { lines: { show: false } },
            yaxis: { lines: { show: true } },
            padding: { top: 18, right: 12, bottom: 4, left: 6 }
          },
          xaxis: {
            categories: categories,
            tickAmount: denseSeries ? 6 : undefined,
            axisBorder: { show: true, color: gridColor },
            axisTicks: { show: false },
            crosshairs: {
              show: true,
              stroke: { color: dark ? '#3f3f46' : '#cbd5e1', width: 1, dashArray: 3 }
            },
            tooltip: { enabled: false },
            labels: {
              rotate: 0,
              hideOverlappingLabels: true,
              style: { colors: axisColor, fontSize: '11px', fontFamily: numericFont }
            }
          },
          yaxis: {
            min: 0,
            max: yMax,
            tickAmount: 5,
            labels: {
              style: { colors: axisColor, fontSize: '11px', fontFamily: numericFont },
              formatter: function (val) { return String(Math.round(val)); }
            }
          },
          annotations: { yaxis: yAnnotations, points: pointAnnotations },
          tooltip: {
            custom: function (ctx) {
              var val = Number(ctx.series[0][ctx.dataPointIndex] || 0);
              var cat = categories[ctx.dataPointIndex] || '';
              var diff = val - avgVal;
              var sign = diff >= 0 ? '+' : '';
              var deltaClass = diff >= 0 ? 'cdc-tip-delta cdc-tip-delta--up' : 'cdc-tip-delta';
              return '<div class="cdc-tip">' +
                '<div class="cdc-tip-head">' + escapeHtml(cat) + '</div>' +
                '<div class="cdc-tip-row">' +
                  '<span class="cdc-tip-label"><span class="cdc-tip-dot" style="background:' + lineColor + '"></span>' + escapeHtml(config.seriesName) + '</span>' +
                  '<span class="cdc-tip-val">' + val + '</span>' +
                '</div>' +
                (avgVal > 0 ? '<div class="' + deltaClass + '">' + sign + diff.toFixed(1) + ' vs period avg</div>' : '') +
              '</div>';
            }
          }
        });
      };

      ChartTheme.create(activityTarget, buildActivityOptions);

      if (intakePanel && rangeSwitch && intakeUrl && typeof window.fetch === 'function') {
        var animateCounters = function (fromState, toState, totalEl, avgEl, peakEl) {
          if (counterRaf) {
            cancelAnimationFrame(counterRaf);
            counterRaf = 0;
          }
          if (reducedMotion || typeof window.requestAnimationFrame !== 'function') {
            if (totalEl) totalEl.textContent = formatInt(toState.total);
            if (avgEl) avgEl.textContent = toState.average.toFixed(1);
            if (peakEl) peakEl.textContent = formatInt(toState.peakValue);
            return;
          }
          var startTime = performance.now();
          var duration = 420;
          var fromTotal = Number(fromState.total || 0);
          var fromAvg = Number(fromState.average || 0);
          var fromPeak = Number(fromState.peakValue || 0);
          var step = function (now) {
            var p = Math.min(1, (now - startTime) / duration);
            var eased = 1 - Math.pow(1 - p, 3);
            if (totalEl) totalEl.textContent = formatInt(Math.round(fromTotal + (toState.total - fromTotal) * eased));
            if (avgEl) avgEl.textContent = (fromAvg + (toState.average - fromAvg) * eased).toFixed(1);
            if (peakEl) peakEl.textContent = formatInt(Math.round(fromPeak + (toState.peakValue - fromPeak) * eased));
            if (p < 1) {
              counterRaf = requestAnimationFrame(step);
            } else {
              counterRaf = 0;
            }
          };
          counterRaf = requestAnimationFrame(step);
        };

        var setActiveRangeButton = function (key) {
          rangeSwitch.querySelectorAll('[data-cdc-range]').forEach(function (btn) {
            var isSelected = btn.getAttribute('data-cdc-range') === key;
            btn.classList.toggle('active', isSelected);
            if (isSelected) {
              btn.setAttribute('aria-current', 'page');
            } else {
              btn.removeAttribute('aria-current');
            }
          });
        };

        var setIntakeError = function (msg) {
          var errEl = intakePanel.querySelector('[data-cdc-intake-error]');
          if (!errEl) return;
          errEl.textContent = msg || '';
          errEl.hidden = !msg;
        };

        var syncAddressRange = function (key) {
          try {
            var nextUrl = new URL(window.location.href);
            if (key === '7d') {
              nextUrl.searchParams.delete('range');
            } else {
              nextUrl.searchParams.set('range', key);
            }
            if (window.SynapseNavigation && typeof window.SynapseNavigation.updateHistory === 'function') {
              window.SynapseNavigation.updateHistory(nextUrl.href, 'replace');
            } else if (window.history && typeof window.history.replaceState === 'function') {
              window.history.replaceState(window.history.state, '', nextUrl.href);
            }
          } catch (_) {
            // Keep existing URL if history update is unavailable.
          }
        };

        var applyPayload = function (payload) {
          var prevState = state;
          state = {
            rangeKey: payload.rangeKey,
            days: Array.isArray(payload.days) ? payload.days : [],
            series: Array.isArray(payload.series) ? payload.series.map(function (n) { return Number(n || 0); }) : [],
            subtitle: String(payload.subtitle || ''),
            avgLabel: String(payload.avgLabel || 'Daily Average'),
            avgUnit: String(payload.avgUnit || '/ day'),
            total: Number(payload.total || 0),
            average: Number(payload.average || 0),
            peakValue: Number(payload.peakValue || 0),
            peakLabel: String(payload.peakLabel || '—')
          };

          var subEl = intakePanel.querySelector('[data-cdc-intake-subtitle]');
          var totalEl = intakePanel.querySelector('[data-cdc-intake-total]');
          var avgLabelEl = intakePanel.querySelector('[data-cdc-intake-avg-label]');
          var avgEl = intakePanel.querySelector('[data-cdc-intake-avg]');
          var avgUnitEl = intakePanel.querySelector('[data-cdc-intake-avg-unit]');
          var peakEl = intakePanel.querySelector('[data-cdc-intake-peak]');
          var peakLabelEl = intakePanel.querySelector('[data-cdc-intake-peak-label]');
          var peakLegendEl = intakePanel.querySelector('[data-cdc-intake-peak-legend]');

          if (subEl) subEl.textContent = state.subtitle;
          if (avgLabelEl) avgLabelEl.textContent = state.avgLabel;
          if (avgUnitEl) avgUnitEl.textContent = state.avgUnit;
          if (peakLabelEl) peakLabelEl.textContent = 'on ' + state.peakLabel;
          if (peakLegendEl) peakLegendEl.hidden = state.peakValue <= 0;
          animateCounters(prevState, state, totalEl, avgEl, peakEl);

          setActiveRangeButton(state.rangeKey);
          setIntakeError('');
          syncAddressRange(state.rangeKey);
          ChartTheme.refresh(activityTarget, !reducedMotion);
        };

        rangeSwitch.addEventListener('click', function (event) {
          if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
          }
          var link = event.target && event.target.closest ? event.target.closest('[data-cdc-range]') : null;
          if (!link) return;

          event.preventDefault();
          var nextRange = link.getAttribute('data-cdc-range') || '7d';
          if (stopped || !activityTarget.isConnected || !['7d', '30d', 'sy'].includes(nextRange)) return;
          if (nextRange === state.rangeKey && !activeController) return;
          var token = ++requestToken;

          if (activeController) {
            activeController.abort();
            activeController = null;
          }

          if (seriesCache[nextRange]) {
            intakePanel.classList.remove('is-loading');
            intakePanel.removeAttribute('aria-busy');
            applyPayload(seriesCache[nextRange]);
            return;
          }

          var previousRange = state.rangeKey;
          setActiveRangeButton(nextRange);
          setIntakeError('');
          intakePanel.classList.add('is-loading');
          intakePanel.setAttribute('aria-busy', 'true');

          var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
          activeController = controller;
          var sep = intakeUrl.indexOf('?') === -1 ? '?' : '&';
          var requestUrl = intakeUrl + sep + 'range=' + encodeURIComponent(nextRange);

          fetch(requestUrl, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            },
            signal: controller ? controller.signal : undefined
          }).then(function (response) {
            if (stopped || token !== requestToken || !activityTarget.isConnected || (controller && controller.signal.aborted)) return null;
            if (window.SynapseCsrf && window.SynapseCsrf.fromResponse(response)) {
              return null;
            }
            if (response.status === 401 || response.status === 403) {
              window.location.assign(link.href);
              return null;
            }
            if (!response.ok) {
              throw new Error('Request failed');
            }
            return response.json();
          }).then(function (data) {
            if (!data || stopped || token !== requestToken || !activityTarget.isConnected || (controller && controller.signal.aborted)) return;
            if (data.rangeKey !== nextRange || !Array.isArray(data.series) || !Array.isArray(data.days) || data.series.length !== data.days.length) {
              throw new Error('Invalid payload');
            }
            seriesCache[nextRange] = data;
            applyPayload(data);
          }).catch(function (err) {
            if (stopped || token !== requestToken || !activityTarget.isConnected || (err && err.name === 'AbortError')) return;
            setActiveRangeButton(previousRange);
            setIntakeError('Unable to update timeframe right now. Please try again.');
          }).finally(function () {
            if (!stopped && token === requestToken && activeController === controller) {
              activeController = null;
              intakePanel.classList.remove('is-loading');
              intakePanel.removeAttribute('aria-busy');
            }
          });
        }, { signal: bindings.signal });
      }

      document.addEventListener('synapse:before-swap', function (event) {
        var swapRoot = event && event.detail && event.detail.root;
        if (!swapRoot || (swapRoot !== activityTarget && !swapRoot.contains(activityTarget))) return;
        stopped = true;
        ++requestToken;
        if (activeController) {
          activeController.abort();
          activeController = null;
        }
        if (counterRaf) {
          cancelAnimationFrame(counterRaf);
          counterRaf = 0;
        }
        bindings.abort();
        delete activityTarget.dataset[config.boundKey];
      }, { signal: bindings.signal });

      if (donutTarget) {
        ChartTheme.create(donutTarget, function (t) {
          var dark = ChartTheme.isDark();
          var sliceGap = dark ? '#151517' : '#ffffff';
          var headingColor = dark ? '#f4f4f5' : '#0f172a';
          var mutedColor = dark ? '#9ca3af' : '#64748b';
          var sliceColors = typeof config.donutColors === 'function'
            ? config.donutColors(t, dark)
            : (dark ? config.donutDarkColors : config.donutLightColors);

          return ChartTheme.donut(t, {
            chart: { height: 168 },
            series: donutData,
            labels: config.donutLabels,
            colors: sliceColors,
            stroke: { width: 3, colors: [sliceGap] },
            legend: { show: false },
            states: {
              hover: { filter: { type: totalDonut === 0 ? 'none' : 'darken', value: 0.92 } },
              active: { filter: { type: 'none' } }
            },
            plotOptions: {
              pie: {
                customScale: 1.04,
                offsetY: 6,
                expandOnClick: false,
                donut: {
                  size: '78%',
                  labels: {
                    show: true,
                    name: {
                      show: true,
                      fontSize: '10px',
                      fontWeight: 700,
                      color: mutedColor,
                      offsetY: 19,
                      formatter: function (label) { return totalDonut === 0 ? config.donutTotalLabel : String(label).toUpperCase(); }
                    },
                    value: {
                      show: true,
                      fontSize: '25px',
                      fontWeight: 700,
                      fontFamily: numericFont,
                      color: headingColor,
                      offsetY: -12,
                      formatter: function (val) { return totalDonut === 0 ? '0' : String(val); }
                    },
                    total: {
                      show: true,
                      showAlways: false,
                      label: config.donutTotalLabel,
                      fontSize: '10px',
                      fontWeight: 700,
                      color: mutedColor,
                      formatter: function () { return String(totalDonut); }
                    }
                  }
                }
              }
            },
            tooltip: {
              enabled: totalDonut > 0,
              followCursor: false,
              fixed: { enabled: true, position: 'topLeft', offsetX: 0, offsetY: 0 },
              custom: function (ctx) {
                if (totalDonut === 0) return '';
                var idx = ctx.seriesIndex;
                var label = ctx.w.globals.labels[idx] || '';
                var val = Number(ctx.series[idx] || 0);
                var pct = Math.round((val / totalDonut) * 100);
                var color = sliceColors[idx] || mutedColor;
                return '<div class="cdc-tip">' +
                  '<div class="cdc-tip-head">' + escapeHtml(config.donutTooltipTitle) + '</div>' +
                  '<div class="cdc-tip-row">' +
                    '<span class="cdc-tip-label"><span class="cdc-tip-dot" style="background:' + color + '"></span>' + escapeHtml(label) + '</span>' +
                    '<span class="cdc-tip-val">' + val + ' (' + pct + '%)</span>' +
                  '</div>' +
                '</div>';
              }
            }
          });
        });
      }

      ChartTheme.initialize();
    };

    pageLoadHandler = function (event) {
      boot(event && event.detail && event.detail.root);
    };
    document.addEventListener('synapse:page-load', pageLoadHandler);
    if (!document.body.classList.contains('is-navigating')) {
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { boot(document); }, { once: true });
      } else {
        boot(document);
      }
    }
  }

  window.SynapseUnitDashboard = {
    mount: mount,
    calcNiceMax: calcNiceMax,
    escapeHtml: fallbackEscapeHtml
  };
})();
