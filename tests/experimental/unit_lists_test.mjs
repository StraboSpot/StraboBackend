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
const stress = ['Pa', 'kPa', 'MPa', 'GPa', 'N m^-2', 'kN mm^-2', 'bar', 'atm', 'kbar', 'Mbar', 'psi', 'ksi']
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
list('Frequency', ['Hz', 'kHz', 'MHz', 'GHz'])

// --- The red text: units taken off a list ---
ok(!getUnitsForVariable('Displacement Rate').includes('N·sec-1'), 'Displacement Rate has no force rate')
ok(!getUnitsForVariable('Loading Rate').includes('mm·sec-1'), 'Loading Rate has no displacement rate')
list('Displacement Rate', ['nm/s', 'μm/s', 'mm·sec-1', 'cm/s', 'inches/s'])
list('Loading Rate', ['N·sec-1', 'kN/s', 'Pounds/s', 'MPa/s', 'bar/s', 'kbar/s', 'psi/s'])

// --- The other green cells ---
list('Sample Length', ['m', 'cm', 'mm', 'μm', 'nm', 'inches'])
list('Stiffness', ['N/m', 'kN·mm-1', 'pounds/inch'])
list('Permeability', ['Darcy', 'mDarcy', 'nDarcy', 'm2'])
list('Weight', ['kg', 'g', 'mg', 'μg', 'ounces', 'pounds'])

// --- Her answers of 2026-12-03 ---
// 1. The sheet is the whole list: its units go in for the variables the app has, marked green or not
//    (N m^-2, kN mm^-2, Mb, GHz, nm/s, ounces, pounds, and dimensionless for porosity)
for (const v of ['Connected Porosity', 'Unconnected Porosity', 'Total Porosity']) list(v, ['dimensionless', '%'])
list('Humidity', ['%'])
list('Fluid Saturation', ['%'])
list('Saturation', ['%'])
list('Effective Pressure', stress)
list('Maximum Stress σ', stress)
// 2. A unit the app already had keeps its spelling
for (const u of ['kbar', 'hour', 'sec', 'min', 'mm·sec-1', 'N·sec-1', 'kN·mm-1', 'sec-1', 'm2', 'cc', 'mm3', 'Volt', 'Amperage', 'Ohm', 'Pa·s', 'degC']) {
  ok(UNIT_TYPES.includes(u), `the unit ${u} keeps its spelling`)
}
for (const u of ['kb', 'hr', 's', 'mm/s', 'N/s', 'kN/mm', 'Mb', 'Volts', 'Amps', 'Ohms']) {
  ok(!UNIT_TYPES.includes(u), `no second spelling ${u} beside the one the app has`)
}
// 4. The second "mm/s" under Displacement Rate was meant as μm/s
ok(getUnitsForVariable('Displacement Rate').includes('μm/s'), 'Displacement Rate offers μm/s')
ok(getUnitsForVariable('Displacement Rate').filter(u => u.startsWith('mm')).length === 1, 'Displacement Rate has one mm unit')
// 5. No new variables for now: the lists hold what they held before, plus only what her
//    "Additional Issues" asked for (apparatus 16 + three σ stress choices + Stress Rate)
ok(PARAMETER_TYPES.length === 20, 'apparatus variables: 20')
ok(PROTOCOL_CONTROL_VARIABLES.length === 24, 'protocol variables: 24, as before')
ok(SAMPLE_PARAMETER_TYPES.length === 12, 'sample variables: 12, as before')
ok(DIMENSION_VARIABLES.length === 8, 'dimension variables: 8, as before')
ok(DATA_PARAMETER_CONTROLS.length === 35, 'data variables: 35, as before')
// 6. The σ stress choices use the stress units (checked in the loop above)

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
