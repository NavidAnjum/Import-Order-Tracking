<footer class="app-footer">
    <p>&copy; 2024 Supply Chain Management Portal. All Rights Reserved.</p>
</footer>
    </div>
</div>

<script>
(function () {
    function formatDateForDisplay(value) {
        if (!value) {
            return '';
        }

        const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!match) {
            return '';
        }

        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const year = match[1];
        const monthIndex = Number(match[2]) - 1;
        const day = match[3];
        const month = months[monthIndex];

        return month ? `${day}-${month}-${year}` : '';
    }

    function formatDateForStorage(value) {
        if (!value) {
            return '';
        }

        const trimmed = String(value).trim();
        if (!trimmed) {
            return '';
        }

        let match = trimmed.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (match) {
            return trimmed;
        }

        match = trimmed.match(/^(\d{1,2})[-\/.\s]+([A-Za-z]{3,9}|\d{1,2})[-\/.\s]+(\d{4})$/);
        if (!match) {
            return '';
        }

        const day = String(match[1]).padStart(2, '0');
        const year = match[3];
        let month = match[2];
        const monthMap = {
            jan: '01', january: '01',
            feb: '02', february: '02',
            mar: '03', march: '03',
            apr: '04', april: '04',
            may: '05',
            jun: '06', june: '06',
            jul: '07', july: '07',
            aug: '08', august: '08',
            sep: '09', sept: '09', september: '09',
            oct: '10', october: '10',
            nov: '11', november: '11',
            dec: '12', december: '12'
        };

        if (/^\d{1,2}$/.test(month)) {
            month = String(month).padStart(2, '0');
        } else {
            month = monthMap[String(month).toLowerCase()] || '';
        }

        if (!month) {
            return '';
        }

        const iso = `${year}-${month}-${day}`;
        const date = new Date(`${iso}T00:00:00`);
        if (Number.isNaN(date.getTime())) {
            return '';
        }

        if (
            date.getFullYear() !== Number(year) ||
            (date.getMonth() + 1) !== Number(month) ||
            date.getDate() !== Number(day)
        ) {
            return '';
        }

        return iso;
    }

    function syncProxyFromSource(source, proxy) {
        proxy.value = formatDateForDisplay(source.value);
        proxy.setCustomValidity('');
    }

    function syncSourceFromProxy(source, proxy) {
        const rawValue = proxy.value.trim();
        if (!rawValue) {
            source.value = '';
            proxy.setCustomValidity('');
            return true;
        }

        const iso = formatDateForStorage(rawValue);
        if (!iso) {
            proxy.setCustomValidity('Use Date-Mon-Year format, for example 07-Jan-2026.');
            return false;
        }

        source.value = iso;
        proxy.value = formatDateForDisplay(iso);
        proxy.setCustomValidity('');
        return true;
    }

    function enhanceDateField(source) {
        if (!source || source.dataset.iotDateEnhanced === '1') {
            return;
        }

        source.dataset.iotDateEnhanced = '1';

        const wrapper = document.createElement('div');
        wrapper.className = 'iot-date-field';

        const proxy = document.createElement('input');
        proxy.type = 'text';
        proxy.className = source.className ? `${source.className} iot-date-proxy` : 'iot-date-proxy';
        proxy.placeholder = 'DD-Mon-YYYY';
        proxy.autocomplete = 'off';
        proxy.dataset.dateProxyFor = source.name || source.id || '';
        proxy.required = source.required;
        proxy.disabled = source.disabled;
        proxy.readOnly = source.readOnly;

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'iot-date-trigger';
        button.textContent = '📅';
        button.setAttribute('aria-label', 'Open date picker');
        button.disabled = source.disabled || source.readOnly;

        const parent = source.parentNode;
        if (!parent) {
            return;
        }

        parent.insertBefore(wrapper, source);
        wrapper.appendChild(proxy);
        wrapper.appendChild(button);
        wrapper.appendChild(source);
        wrapper.style.flexWrap = 'wrap';
        source.classList.add('iot-date-source');

        if (source.style.width) {
            proxy.style.width = source.style.width;
        }

        syncProxyFromSource(source, proxy);

        proxy.addEventListener('blur', function () {
            syncSourceFromProxy(source, proxy);
        });

        proxy.addEventListener('change', function () {
            syncSourceFromProxy(source, proxy);
        });

        source.addEventListener('change', function () {
            syncProxyFromSource(source, proxy);
        });

        button.addEventListener('click', function () {
            if (source.disabled || source.readOnly) {
                return;
            }

            source.focus({ preventScroll: true });
            if (typeof source.showPicker === 'function') {
                source.showPicker();
            } else {
                source.click();
            }
        });

        const form = source.form;
        if (form && !form.dataset.iotDateBound) {
            form.dataset.iotDateBound = '1';
            form.addEventListener('submit', function (event) {
                const proxies = form.querySelectorAll('.iot-date-proxy');
                for (const field of proxies) {
                    const sourceField = field.parentElement ? field.parentElement.querySelector('.iot-date-source') : null;
                    if (!sourceField || sourceField.disabled) {
                        continue;
                    }

                    const isValid = syncSourceFromProxy(sourceField, field);
                    if (field.required && !field.value.trim()) {
                        field.setCustomValidity('This date is required.');
                    }

                    if (!field.checkValidity() || !isValid) {
                        field.reportValidity();
                        event.preventDefault();
                        return;
                    }
                }
            });
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[type="date"]').forEach(enhanceDateField);
    });
})();
</script>

</body>
</html>
