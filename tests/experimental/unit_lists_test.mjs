// The dependent unit lists of StraboExperimental (experimental/src/schemas/laps-enums.js)
// against the "Parameter Units of Measure" sheet, Claire Martin, 2026-12-02
// (docs/Experimental_Fixes). Run: node tests/experimental/unit_lists_test.mjs
import {
  PARAMETER_TYPES, SAMPLE_PARAMETER_TYPES, DIMENSION_VARIABLES, PROTOCOL_CONTROL_VARIABLES,
  DATA_PARAMETER_CONTROLS, UNIT_TYPES, getUnitsForVariable, getUnitOptions, withCurrent
} from '../../experimental/src/schemas/laps-enums.js'

let pass = 0, fail = 0
function ok(cond, what) {
  if (cond) { pass++ } else { fail++; console.log('FAIL: ' + what) }
}
function same(a, b) { return a.length === b.length && a.every((x, i) => x === b[i]) }
function list(variable, expected) {
  const got = getUnitsForVariable(variable)
  ok(same(got, expected), `${variable}: expected [${expected}] got [${got}]`)
}
const full = (v) => getUnitsForVariable(v) === UNIT_TYPES

// --- Her "Additional Issues" list ---
ok(UNIT_TYPES.includes('Millistrain') && !UNIT_TYPES.includes('milistrain'), 'Millistrain spelled with two Ls')
ok(UNIT_TYPES.includes('Kelvin') && !UNIT_TYPES.includes('degK'), 'Kelvin replaces degK')
list('Time t', ['sec', 'ms', 'μs', 'ns', 'min', 'hour', 'days', 'weeks'])
const stress = ['Pa', 'kPa', 'MPa', 'GPa', 'bar', 'atm', 'kbar', 'psi', 'ksi']
list('Confining Pressure Pc', stress)
list('Pore Pressure Pp', stress)
for (const n of [1, 2, 3]) {
  list(`Stress σ${n}`, stress)
  list(`Strain Rate ε${n}/dt`, ['sec-1'])
  list(`Strain ε${n}`, ['dimensionless', '%', 'Millistrain'])
  list(`Force F${n}`, ['N', 'kN', 'Pounds wt'])
  ok(PROTOCOL_CONTROL_VARIABLES.filter(v => v === `Force F${n}`).length === 1, `Force F${n} listed once`)
  ok(PARAMETER_TYPES.includes(`Direction ${n} - Displacement`), `Direction ${n} - Displacement offered`)
  ok(PARAMETER_TYPES.includes(`Direction ${n} - Load`), `Direction ${n} - Load offered`)
  ok(PARAMETER_TYPES.includes(`σ${n} - Stress`), `σ${n} - Stress offered`)
  ok(!PARAMETER_TYPES.includes(`σ${n}-Displacement`) && !PARAMETER_TYPES.includes(`σ${n}-Load`), `old σ${n} names no longer offered`)
  list(`Direction ${n} - Displacement`, ['m', 'cm', 'mm', 'μm', 'nm', 'inches'])
  list(`Direction ${n} - Load`, ['N', 'kN', 'Pounds wt'])
  list(`σ${n} - Stress`, stress)
  // a saved apparatus that still holds the old name keeps its short list
  list(`σ${n}-Displacement`, ['m', 'cm', 'mm', 'μm', 'nm', 'inches'])
  list(`σ${n}-Load`, ['N', 'kN', 'Pounds wt'])
}
ok(PARAMETER_TYPES.includes('Stress Rate'), 'Stress Rate is an apparatus parameter')
list('Stress Rate', ['MPa/s', 'bar/s', 'kbar/s', 'psi/s'])
list('Temperature T', ['degC', 'Kelvin'])
list('Temperature', ['degC', 'Kelvin'])
list('Density', ['kg/m^3', 'g/cm^3'])
list('Frequency', ['Hz', 'kHz', 'MHz'])

// --- The red text: units taken off a list ---
ok(!getUnitsForVariable('Displacement Rate').includes('N·sec-1'), 'Displacement Rate has no force rate')
ok(!getUnitsForVariable('Loading Rate').includes('mm·sec-1'), 'Loading Rate has no displacement rate')
list('Displacement Rate', ['mm·sec-1', 'cm/s', 'inches/s'])
list('Loading Rate', ['N·sec-1', 'kN/s', 'Pounds/s', 'MPa/s', 'bar/s', 'kbar/s', 'psi/s'])

// --- The other green cells ---
list('Sample Length', ['m', 'cm', 'mm', 'μm', 'nm', 'inches'])
list('Stiffness', ['N/m', 'kN·mm-1', 'pounds/inch'])
list('Permeability', ['Darcy', 'mDarcy', 'nDarcy', 'm2'])
list('Weight', ['kg', 'g', 'mg', 'μg'])

// --- Structure ---
const everyVariable = [...PARAMETER_TYPES, ...SAMPLE_PARAMETER_TYPES, ...DIMENSION_VARIABLES,
  ...PROTOCOL_CONTROL_VARIABLES, ...DATA_PARAMETER_CONTROLS]
for (const v of everyVariable) {
  for (const u of getUnitsForVariable(v)) ok(UNIT_TYPES.includes(u), `${v}: unit ${u} is missing from the full list`)
  ok(getUnitsForVariable(v).length > 0, `${v} has units`)
}
ok(new Set(UNIT_TYPES).size === UNIT_TYPES.length, 'the full list has no unit twice')
for (const l of [PARAMETER_TYPES, SAMPLE_PARAMETER_TYPES, DIMENSION_VARIABLES, PROTOCOL_CONTROL_VARIABLES, DATA_PARAMETER_CONTROLS]) {
  ok(new Set(l).size === l.length, 'no variable twice in a list: ' + l[0])
}
// variables that still show the full list (none of these was asked for)
const stillFull = everyVariable.filter(full)
console.log('Variables that still show the full list: ' + [...new Set(stillFull)].join(', '))

// --- Saved records that hold an older value keep showing it ---
ok(getUnitOptions('Strain ε1', 'milistrain').includes('milistrain'), 'saved milistrain still shown')
ok(getUnitOptions('Temperature', 'degK').includes('degK'), 'saved degK still shown')
ok(getUnitOptions('Displacement Rate', 'N·sec-1').includes('N·sec-1'), 'saved removed unit still shown')
ok(!getUnitOptions('Strain ε1', '').includes(''), 'an empty unit adds nothing')
ok(same(getUnitOptions('Strain ε1', '%'), getUnitsForVariable('Strain ε1')), 'a current unit adds nothing')
ok(same(getUnitOptions('Strain ε1', null), getUnitsForVariable('Strain ε1')), 'null adds nothing')
ok(withCurrent(PARAMETER_TYPES, 'σ1-Displacement').includes('σ1-Displacement'), 'saved σ1-Displacement still shown')
ok(withCurrent(PARAMETER_TYPES, 'σ1-Displacement').length === PARAMETER_TYPES.length + 1, 'old name added once')
ok(withCurrent(PARAMETER_TYPES, 'Stiffness') === PARAMETER_TYPES, 'a current name adds nothing')
ok(!PARAMETER_TYPES.includes('σ1-Displacement'), 'withCurrent does not change the list itself')

console.log(`${pass} passed, ${fail} failed`)
process.exit(fail ? 1 : 0)
