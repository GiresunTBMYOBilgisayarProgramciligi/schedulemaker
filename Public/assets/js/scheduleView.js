/**
 * Program kartlarının görünüm davranışları: sınav programı hafta navigasyonu ve
 * mobilde (<768px) programın gün gün gösterilmesi (tek gün görünümü, gün seçici, kaydırma).
 *
 * Program gösterilen her sayfada yüklenir; sayfada hazır gelen .schedule-card'lar otomatik ilklendirilir.
 * AJAX ile yüklenen/yenilenen kartlar için window.ScheduleView.init(container) çağrılır
 * (container bir .schedule-card ya da kartları içeren herhangi bir eleman olabilir).
 */
(function () {
    'use strict';

    const DAY_ABBREVIATIONS = {
        'Pazartesi': 'Pzt', 'Salı': 'Sal', 'Çarşamba': 'Çar', 'Perşembe': 'Per',
        'Cuma': 'Cum', 'Cumartesi': 'Cmt', 'Pazar': 'Paz',
    };

    /** Verilen eleman kartın kendisiyse onu, değilse içindeki tüm program kartlarını döner */
    function cardsOf(container) {
        if (!container) return [];
        if (container.matches && container.matches('.schedule-card')) return [container];
        return Array.from(container.querySelectorAll('.schedule-card'));
    }

    function initWeekNavigation(container) {
        cardsOf(container).forEach(card => {
            const weekCount = parseInt(card.dataset.weekCount) || card.querySelectorAll('table.schedule-table').length;
            if (weekCount <= 1) return;

            const prevBtn = card.querySelector('.prev-week');
            const nextBtn = card.querySelector('.next-week');
            const label = card.querySelector('.current-week-label');
            let currentWeekIndex = 0;

            if (!prevBtn || !nextBtn) return;
            // Aynı butonlara ikinci kez bağlanma (kart içeriği yenilenince butonlar da yenilenir)
            if (prevBtn.dataset.scheduleViewWeekNav === 'true') return;
            prevBtn.dataset.scheduleViewWeekNav = 'true';

            const switchWeek = (weekIndex) => {
                const tables = card.querySelectorAll('table.schedule-table');
                tables.forEach(t => {
                    t.classList.add('d-none');
                    t.classList.remove('active');
                });

                const targetTable = card.querySelector(`table.schedule-table[data-week-index="${weekIndex}"]`);
                if (targetTable) {
                    targetTable.classList.remove('d-none');
                    targetTable.classList.add('active');
                    currentWeekIndex = weekIndex;
                }

                if (label) label.textContent = `${weekIndex + 1}. Hafta`;
                if (prevBtn) prevBtn.disabled = (weekIndex === 0);
                if (nextBtn) nextBtn.disabled = (weekIndex === weekCount - 1);
                card.dispatchEvent(new CustomEvent('scheduleWeekChanged', { detail: { weekIndex } }));
            };

            prevBtn.addEventListener('click', () => {
                if (currentWeekIndex > 0) {
                    switchWeek(currentWeekIndex - 1);
                }
            });

            nextBtn.addEventListener('click', () => {
                if (currentWeekIndex < weekCount - 1) {
                    switchWeek(currentWeekIndex + 1);
                }
            });

            // İlk haftayı aktif et
            switchWeek(0);
        });
    }

    function initMobileDayNavigation(container) {
        cardsOf(container).forEach(card => {
            const tableWrapper = card.querySelector('.schedule-table-wrapper');
            if (!tableWrapper) return;

            // Varsa eski navigasyonu kaldır
            const oldNav = card.querySelector('.mobile-day-navigation');
            if (oldNav) {
                oldNav.remove();
            }

            const tables = card.querySelectorAll('table.schedule-table');
            if (tables.length === 0) return;

            const firstTable = tables[0];
            const dayHeaders = Array.from(firstTable.querySelectorAll('thead th[data-day-index]'));
            if (dayHeaders.length <= 1) return;

            const days = dayHeaders.map(th => {
                const dayIndex = parseInt(th.dataset.dayIndex, 10);
                const dayName = th.dataset.dayName || th.textContent.replace(/<[^>]*>/g, '').trim();
                // Pazartesi/Pazar ve Cuma/Cumartesi ilk 3 harfte aynı olduğu için standart kısaltmalar kullanılır
                const shortName = DAY_ABBREVIATIONS[dayName] || (dayName.length > 3 ? dayName.substring(0, 3) : dayName);
                return { index: dayIndex, name: dayName, shortName: shortName };
            });

            tableWrapper.classList.add('mobile-day-view');

            // Bugünün gün indeksini hesapla (Pazartesi=0, Salı=1, ..., Pazar=6)
            const now = new Date();
            const jsDay = now.getDay();
            const currentWeekdayIndex = (jsDay === 0) ? 6 : (jsDay - 1);
            // Kart yenilendiyse (ör. düzenleme sonrası) son seçilen gün korunur
            const savedDayIndex = parseInt(card.dataset.mobileActiveDay, 10);
            let activeDayIndex = days.some(d => d.index === savedDayIndex) ? savedDayIndex
                : (days.some(d => d.index === currentWeekdayIndex) ? currentWeekdayIndex : days[0].index);

            // Mobil navigasyon DOM bileşeni
            const nav = document.createElement('div');
            nav.className = 'mobile-day-navigation d-md-none mb-3';
            nav.innerHTML = `
                <div class="mobile-day-nav-card shadow-xs">
                    <div class="d-flex align-items-center justify-content-between">
                        <button type="button" class="btn btn-sm btn-outline-primary mobile-day-nav-btn prev-day-btn" title="Önceki Gün" aria-label="Önceki Gün">
                            <i class="bi bi-chevron-left"></i>
                        </button>
                        <div class="text-center px-2 flex-grow-1 user-select-none">
                            <div class="fw-bold text-primary fs-6 current-day-name"></div>
                            <div class="text-muted small current-day-date d-none" style="font-size: 0.75rem;"></div>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-primary mobile-day-nav-btn next-day-btn" title="Sonraki Gün" aria-label="Sonraki Gün">
                            <i class="bi bi-chevron-right"></i>
                        </button>
                    </div>
                    <div class="mobile-day-pills d-flex justify-content-between gap-1 mt-2 w-100 flex-wrap">
                        ${days.map(d => `
                            <button type="button" class="btn btn-xs rounded-pill mobile-day-pill flex-fill btn-light border text-secondary" data-day-index="${d.index}">
                                ${d.shortName}
                            </button>
                        `).join('')}
                    </div>
                </div>
            `;

            tableWrapper.parentNode.insertBefore(nav, tableWrapper);

            // Varsa eski mql dinleyicisini durdur
            if (card.__mqlController) {
                card.__mqlController.abort();
                delete card.__mqlController;
            }

            // Mobilde tek gün görünümünde lunch-break-cell'in colspan değerini 1 yap
            // Böylece tarayıcı tablo motoru gereksiz boş sütun alanı bırakmaz ve gün tüm genişliği kaplar!
            const mql = window.matchMedia('(max-width: 767.98px)');
            const updateColspans = (isMobile) => {
                card.querySelectorAll('.lunch-break-cell').forEach(cell => {
                    if (!cell.dataset.desktopColspan) {
                        cell.dataset.desktopColspan = cell.getAttribute('colspan') || '5';
                    }
                    cell.colSpan = isMobile ? 1 : parseInt(cell.dataset.desktopColspan, 10);
                });
            };
            updateColspans(mql.matches);

            // Hafta seçici mobilde gün seçicinin hemen üstünde, geniş ekranda kart başlığındaki yerinde durur
            const weekNav = card.querySelector('.week-navigation');
            if (weekNav && !card.__weekNavHome?.isConnected) {
                card.__weekNavHome = document.createComment('hafta seçici');
                weekNav.before(card.__weekNavHome);
            }
            const placeWeekNav = (isMobile) => {
                if (weekNav) isMobile ? nav.before(weekNav) : card.__weekNavHome.after(weekNav);
            };
            placeWeekNav(mql.matches);

            const mqlController = new AbortController();
            mql.addEventListener('change', (e) => {
                updateColspans(e.matches);
                placeWeekNav(e.matches);
            }, { signal: mqlController.signal });
            card.__mqlController = mqlController;

            const dayNameEl = nav.querySelector('.current-day-name');
            const dayDateEl = nav.querySelector('.current-day-date');
            const prevBtn = nav.querySelector('.prev-day-btn');
            const nextBtn = nav.querySelector('.next-day-btn');
            const pills = nav.querySelectorAll('.mobile-day-pill');

            const updateView = (dayIndex) => {
                activeDayIndex = dayIndex;
                card.dataset.mobileActiveDay = dayIndex;

                tables.forEach(t => {
                    t.setAttribute('data-active-day', dayIndex);
                });

                const activeTable = card.querySelector('table.schedule-table.active') || tables[0];
                const th = activeTable.querySelector(`thead th[data-day-index="${dayIndex}"]`);

                let dayName = "";
                let dayDate = "";
                if (th) {
                    dayName = th.dataset.dayName || "";
                    dayDate = th.dataset.dayDate || "";
                    if (!dayName) {
                        const small = th.querySelector('small');
                        if (small) {
                            dayDate = small.textContent.trim();
                            dayName = th.childNodes[0]?.textContent?.trim() || "";
                        } else {
                            dayName = th.textContent.trim();
                        }
                    }
                } else {
                    const found = days.find(d => d.index === dayIndex);
                    dayName = found ? found.name : "";
                }

                dayNameEl.textContent = dayName;
                if (dayDate) {
                    dayDateEl.textContent = dayDate;
                    dayDateEl.classList.remove('d-none');
                } else {
                    dayDateEl.classList.add('d-none');
                }

                const currentPos = days.findIndex(d => d.index === dayIndex);
                prevBtn.disabled = (currentPos <= 0);
                nextBtn.disabled = (currentPos >= days.length - 1);

                pills.forEach(pill => {
                    const pIndex = parseInt(pill.dataset.dayIndex, 10);
                    if (pIndex === dayIndex) {
                        pill.className = 'btn btn-xs rounded-pill mobile-day-pill btn-primary shadow-xs active';
                    } else {
                        pill.className = 'btn btn-xs rounded-pill mobile-day-pill btn-light border text-secondary';
                    }
                });
            };

            prevBtn.addEventListener('click', () => {
                const currentPos = days.findIndex(d => d.index === activeDayIndex);
                if (currentPos > 0) {
                    updateView(days[currentPos - 1].index);
                }
            });

            nextBtn.addEventListener('click', () => {
                const currentPos = days.findIndex(d => d.index === activeDayIndex);
                if (currentPos < days.length - 1) {
                    updateView(days[currentPos + 1].index);
                }
            });

            pills.forEach(pill => {
                pill.addEventListener('click', () => {
                    const targetIndex = parseInt(pill.dataset.dayIndex, 10);
                    updateView(targetIndex);
                });
            });

            // Sınav haftası değiştiğinde tarih etiketini güncelle
            // (kart yenilenince eski içeriğe bağlı dinleyici mql dinleyicisiyle birlikte kaldırılır)
            card.addEventListener('scheduleWeekChanged', () => {
                updateView(activeDayIndex);
            }, { signal: mqlController.signal });

            // Dokunmatik kaydırma (touch swipe) desteği
            let touchStartX = 0;
            let touchStartY = 0;
            tableWrapper.addEventListener('touchstart', (e) => {
                if (e.touches.length === 1) {
                    touchStartX = e.touches[0].clientX;
                    touchStartY = e.touches[0].clientY;
                }
            }, { passive: true });

            tableWrapper.addEventListener('touchend', (e) => {
                if (!touchStartX || !touchStartY || e.changedTouches.length === 0) return;
                const touchEndX = e.changedTouches[0].clientX;
                const touchEndY = e.changedTouches[0].clientY;
                const diffX = touchEndX - touchStartX;
                const diffY = touchEndY - touchStartY;
                touchStartX = 0;
                touchStartY = 0;

                if (Math.abs(diffX) > 40 && Math.abs(diffX) > Math.abs(diffY) * 1.5) {
                    const currentPos = days.findIndex(d => d.index === activeDayIndex);
                    if (diffX < 0 && currentPos < days.length - 1) {
                        updateView(days[currentPos + 1].index);
                    } else if (diffX > 0 && currentPos > 0) {
                        updateView(days[currentPos - 1].index);
                    }
                }
            }, { passive: true });

            // İlk açılış render'ı
            updateView(activeDayIndex);
        });
    }

    function init(container = document) {
        initWeekNavigation(container);
        initMobileDayNavigation(container);
    }

    window.ScheduleView = { init, initWeekNavigation, initMobileDayNavigation };

    const initPage = () => {
        if (document.querySelector('.schedule-card')) init(document);
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPage);
    } else {
        initPage();
    }
})();
