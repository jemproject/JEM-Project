/** Fixed, local SVG symbols shared by the editor and the event seat selector. */
(() => {
    'use strict';
    const ns = 'http://www.w3.org/2000/svg';
    const symbols = Object.freeze({
        armchair: ['M5 3H19V7H22V19Q22 22 19 22H5Q2 22 2 19V7H5Z'],
        chair: ['M4 3H20V17H22V22H2V17H4Z'],
        stool: ['M12 2A10 10 0 1 1 12 22A10 10 0 1 1 12 2Z'],
        wheelchair: ['M12 1A3 3 0 1 1 12 7A3 3 0 1 1 12 1Z', 'M11 8V13H18L21 21H23 M7 12A6 6 0 1 0 16 20'],
        child: ['M12 2A3 3 0 1 1 12 8A3 3 0 1 1 12 2Z', 'M4 10L9 12H15L20 10 M12 10V16 M8 22L12 16L16 22'],
    });

    /** @returns {SVGElement} An inert SVG element constructed from local numeric data. */
    function node(tag, attributes) {
        const element = document.createElementNS(ns, tag);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
    }

    /**
     * Draw a known seat silhouette inside its authoritative rectangular footprint.
     * @returns {boolean} False for the default rectangle or an unknown symbol.
     */
    function seat(parent, symbol, x, y, width, height) {
        if (!Object.hasOwn(symbols, symbol)) return false;
        const group = node('g', {transform: `translate(${x - width / 2},${y - height / 2}) scale(${width / 24},${height / 24})`,
            'aria-hidden': 'true', 'pointer-events': 'none', 'data-seat-glyph': symbol});
        symbols[symbol].forEach((path, index) => group.append(node('path', {d: path,
            class: 'jem-seat-symbol', ...(index ? {style: 'fill:none'} : {}), 'vector-effect': 'non-scaling-stroke'})));
        parent.append(group);
        return true;
    }

    /**
     * Draw a decorative object centred at its parent transform; never creates a seat.
     * @returns {void}
     */
    function decoration(parent, item) {
        const width = Number(item.width), height = Number(item.height);
        const style = {class: 'jem-plan-object-shape', fill: item.fill || '#dcebf6', stroke: item.stroke || '#315e7c',
            'stroke-width': 1.5, 'fill-opacity': item.kind === 'label' ? .25 : 1};
        if (item.kind === 'ellipse') {
            parent.append(node('ellipse', {cx: 0, cy: 0, rx: width / 2, ry: height / 2, ...style}));
        } else if (item.kind === 'line') {
            parent.append(node('rect', {x: -width / 2, y: -height / 2, width, height, class: 'jem-plan-object-hitbox', fill: 'transparent', stroke: 'none'}));
            parent.append(node('line', {x1: -width / 2, x2: width / 2, y1: 0, y2: 0, ...style, 'stroke-width': 2}));
        } else {
            parent.append(node('rect', {x: -width / 2, y: -height / 2, width, height, ...style}));
            if (item.kind === 'stairs') {
                for (let index = 1; index < 6; index++) {
                    parent.append(node('line', {x1: -width / 2, x2: width / 2,
                        y1: -height / 2 + index * height / 6, y2: -height / 2 + index * height / 6,
                        ...style, fill: 'none', 'pointer-events': 'none'}));
                }
            }
        }
    }

    window.JemPlanShapes = Object.freeze({seat, decoration});
})();
