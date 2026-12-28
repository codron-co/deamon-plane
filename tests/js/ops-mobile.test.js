"use strict";

const { test } = require("node:test");
const assert = require("node:assert/strict");
const mobile = require("../../public/js/ops-mobile.js");

const cell = function (facts) {
    return Object.assign({ check: false, name: false, chipOnly: false, chipLead: false, actions: false, empty: false, field: false, span: false }, facts);
};

test("the named cell is the title and the last chip is the status", function () {
    const roles = mobile.cellRoles([
        cell({ chipOnly: true }), cell({ name: true }), cell({ chipOnly: true }), cell({}), cell({ empty: true }), cell({ actions: true }),
    ]);

    assert.deepEqual(roles, ["meta", "title", "status", "meta", "empty", "actions"]);
});

test("without a named cell the first plain text is the title", function () {
    assert.deepEqual(
        mobile.cellRoles([cell({ check: true }), cell({}), cell({ field: true })]),
        ["check", "title", "field"],
    );
});

test("a cell with its own name never doubles as the status", function () {
    assert.deepEqual(mobile.cellRoles([cell({ name: true, chipOnly: true }), cell({})]), ["title", "meta"]);
});

test("a state with a reason under it takes the whole line and is not the title", function () {
    assert.deepEqual(mobile.cellRoles([cell({ chipLead: true }), cell({}), cell({})]), ["note", "title", "meta"]);
});

test("tables become cards on a phone, on a tablet only when they overflow", function () {
    assert.equal(mobile.wantsCards(390, 300, 358), true);
    assert.equal(mobile.wantsCards(768, 700, 734), false);
    assert.equal(mobile.wantsCards(768, 980, 734), true);
    assert.equal(mobile.wantsCards(1440, 1500, 1100), false);
});

test("dashes count as an empty cell", function () {
    assert.equal(mobile.isEmptyText(" — "), true);
    assert.equal(mobile.isEmptyText("0"), false);
});

test("a menu moves back inside the screen and never past its start", function () {
    assert.equal(mobile.shiftInside(-82, 98, 0, 390, 8), 90);
    assert.equal(mobile.shiftInside(300, 420, 0, 390, 8), -38);
    assert.equal(mobile.shiftInside(40, 200, 0, 390, 8), 0);
    assert.equal(mobile.shiftInside(100, 600, 0, 390, 8), -92);
});
