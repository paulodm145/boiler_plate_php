'use strict';

// Runner minimo dos testes de JS (sem npm). So no dev, num container Node:
//   docker run --rm -v "$(pwd):/app" -w /app node:20-alpine node scripts/js-tests/run.js
const fs = require('fs');
const path = require('path');
const assert = require('assert');

let total = 0;
let failures = 0;

global.test = function (name, fn) {
    total++;

    try {
        fn();
        console.log('  \u001b[32m✓\u001b[0m ' + name);
    } catch (error) {
        failures++;
        console.log('  \u001b[31m✗\u001b[0m ' + name + '\n      ' + String(error.message).split('\n').join('\n      '));
    }
};

global.equal = function (actual, expected, message) {
    assert.deepStrictEqual(actual, expected, message);
};

for (const file of fs.readdirSync(__dirname).filter((name) => name.endsWith('.test.js')).sort()) {
    console.log('\n' + file);
    require(path.join(__dirname, file));
}

console.log('\n' + total + ' testes, ' + failures + ' falhas');
process.exit(failures === 0 ? 0 : 1);
