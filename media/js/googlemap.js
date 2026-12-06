/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

(function (window, document) {
    'use strict';

    function markerStyle(maps, data) {
        if (data.typeIcon) {
            var probe = document.createElement('span');
            probe.className = data.typeIcon;
            probe.hidden = true;
            document.body.appendChild(probe);
            var style = window.getComputedStyle(probe, '::before');
            var glyph = style.content.replace(/^['"]|['"]$/g, '');
            var fontFamily = style.fontFamily;
            var fontWeight = style.fontWeight;
            probe.remove();

            if (glyph && glyph !== 'none' && glyph !== 'normal') {
                return {
                    icon: {
                        path: 'M16 0C7.16 0 0 7.16 0 16c0 12 16 28 16 28s16-16 16-28C32 7.16 24.84 0 16 0z',
                        fillColor: data.typeColor,
                        fillOpacity: 1,
                        strokeColor: '#ffffff',
                        strokeWeight: 2,
                        anchor: new maps.Point(16, 44),
                        labelOrigin: new maps.Point(16, 16)
                    },
                    label: {text: glyph, color: data.typeIconColor, fontFamily: fontFamily, fontWeight: fontWeight}
                };
            }
        }

        return {
            icon: {url: data.marker, scaledSize: new maps.Size(32, 32), anchor: new maps.Point(16, 32)}
        };
    }

    window.jemInitGoogleDetailMaps = function () {
        var maps = window.google.maps;

        document.querySelectorAll('.jem-google-detail-map').forEach(function (element) {
            var data = element.dataset;
            var position = {lat: Number(data.latitude), lng: Number(data.longitude)};

            var map = new maps.Map(element, {center: position, zoom: 14});
            var marker = new maps.Marker(Object.assign({
                map: map,
                position: position,
                title: data.title
            }, markerStyle(maps, data)));

            var content = document.createElement('div');
            var title = document.createElement('strong');
            title.textContent = data.title;
            content.appendChild(title);
            if (data.address) {
                var address = document.createElement('div');
                address.textContent = data.address;
                content.appendChild(address);
            }

            var infoWindow = new maps.InfoWindow({content: content, disableAutoPan: true});
            marker.addListener('click', function () {
                infoWindow.open({map: map, anchor: marker});
            });
        });
    };
}(window, document));
