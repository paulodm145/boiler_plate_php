'use strict';

const F = require('../../public/assets/js/app/format.js');

test('digits e alnumUpper limpam a entrada', () => {
    equal(F.digits('a1.2-3'), '123');
    equal(F.alnumUpper('12.ab-c'), '12ABC');
});

test('pattern: # digito, A letra maiuscula, X alfanumerico, literais no meio', () => {
    equal(F.pattern('12ab', '##.AA'), '12.AB');
    equal(F.pattern('1', '##.AA'), '1');
    equal(F.pattern('12', '##.AA'), '12');
    equal(F.pattern('1a2b', 'XX-XX'), '1A-2B');
    equal(F.pattern('ab12', '##.AA'), '12');
});

test('cpf completo, parcial e colado com lixo', () => {
    equal(F.cpf('52998224725'), '529.982.247-25');
    equal(F.cpf('5299'), '529.9');
    equal(F.cpf(' 529.982.247-25xyz99'), '529.982.247-25');
});

test('cnpj alfanumerico vira maiusculo, verificadores so digitos', () => {
    equal(F.cnpj('12.abc.345/01de-35'), '12.ABC.345/01DE-35');
    equal(F.cnpj('11222333000181'), '11.222.333/0001-81');
    equal(F.cnpj('12ABC34501DEXY'), '12.ABC.345/01DE');
    equal(F.cnpj('12AB'), '12.AB');
});

test('cep, telefone fixo e celular, data', () => {
    equal(F.cep('29100000'), '29100-000');
    equal(F.phone('2733334444'), '(27) 3333-4444');
    equal(F.phone('27999991234'), '(27) 99999-1234');
    equal(F.phone('279'), '(27) 9');
    equal(F.date('24112026'), '24/11/2026');
    equal(F.date('2411'), '24/11');
});

test('money: digitado em centavos, colado em BR ou com ponto decimal', () => {
    equal(F.money('123456'), '1.234,56');
    equal(F.money('5'), '0,05');
    equal(F.money('1.234,56'), '1.234,56');
    equal(F.money('1234.56'), '1.234,56');
    equal(F.money('1234,5'), '1.234,50');
    equal(F.money(''), '');
    equal(F.money('0000123'), '1,23');
});

test('decimal: quem digita controla a virgula, milhar automatico, casas cortadas', () => {
    equal(F.decimal('1234,5678', 3), '1.234,567');
    equal(F.decimal('1234', 3), '1.234');
    equal(F.decimal('1234,', 2), '1.234,');
    equal(F.decimal('0,5', 2), '0,5');
    equal(F.decimal('abc', 2), '');
});

test('integer com e sem milhar', () => {
    equal(F.integer('1234567'), '1.234.567');
    equal(F.integer('0587', false), '0587');
    equal(F.integer('12a3', false), '123');
});

test('parseDateBr valida o calendario real', () => {
    equal(F.parseDateBr('24/11/2026'), { y: 2026, m: 11, d: 24 });
    equal(F.parseDateBr('31/02/2026'), null);
    equal(F.parseDateBr('29/02/2025'), null);
    equal(F.parseDateBr('29/02/2028'), { y: 2028, m: 2, d: 29 });
    equal(F.parseDateBr('24/11'), null);
});

test('conversao BR <-> ISO', () => {
    equal(F.isoFromBr('24/11/2026'), '2026-11-24');
    equal(F.isoFromBr('31/02/2026'), null);
    equal(F.brFromIso('2026-11-24'), '24/11/2026');
    equal(F.brFromIso('lixo'), '');
    equal(F.formatDateBr(2026, 1, 5), '05/01/2026');
});

test('monthGrid: 6 semanas comecando no domingo', () => {
    const grid = F.monthGrid(2026, 11);

    equal(grid.length, 6);
    equal(grid[0].length, 7);
    equal(grid[0][0], { y: 2026, m: 11, d: 1, outside: false });
    equal(grid[0][6].d, 7);

    const march = F.monthGrid(2026, 3);
    equal(march[0][0], { y: 2026, m: 3, d: 1, outside: false });

    const january = F.monthGrid(2026, 1);
    equal(january[0][0], { y: 2025, m: 12, d: 28, outside: true });
});

test('money: inteiro BR com milhar mantem o valor (o servidor le 1.000 como mil)', () => {
    equal(F.money('1.000'), '1.000,00');
    equal(F.money('R$ 1.500'), '1.500,00');
    equal(F.money('12.345.678'), '12.345.678,00');
    equal(F.money('1.50'), '1,50');
});

test('decimal: ponto como separador decimal quando nao pode ser milhar; sinal mantido', () => {
    equal(F.decimal('1.5', 3), '1,5');
    equal(F.decimal('1234.567', 3), '1.234,567');
    equal(F.decimal('1.234', 3), '1.234');
    equal(F.decimal('1.234,5', 3), '1.234,5');
    equal(F.decimal('-1,5', 2), '-1,5');
    equal(F.decimal('-', 2), '-');
});

test('decimal na digitacao: os pontos sao o milhar que a propria mascara pos', () => {
    equal(F.decimal('1.2345', 3, true), '12.345');
    equal(F.decimal('1.234,5', 3, true), '1.234,5');
});
