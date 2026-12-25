import assert from 'node:assert/strict'
import test from 'node:test'
import { certificate, code, control, digits, dilution, drop, dropShape, flask, label, letter, liquidRows, lock, placeFor } from '../../resources/js/Support/wellPlate.mjs'

const screens = [
  ['side', 54, 31, 0], ['side', 51, 35, 0], ['side', 69, 36, 0], ['side', 120, 34, 0],
  ['below', 26, 52, 21], ['below', 25, 40, 19], ['below', 24, 30, 20], ['below', 55, 74, 14],
  ['corner', 26, 22, 0], ['corner', 48, 40, 0],
]
const pictures = { label, dilution, control, certificate, flask, drop, lock, letter, error: digits(404) }
const lines = (wells, cols) => Array.from({ length: wells.length / cols }, (_, row) => wells.slice(row * cols, (row + 1) * cols))

test('every picture returns one drawable well per position on any screen', () => {
  for (const [place, cols, rows, clear] of screens) {
    for (const [name, picture] of Object.entries(pictures)) {
      const wells = picture(cols, rows, placeFor(place, cols, rows, clear))
      assert.equal(wells.length, cols * rows, name)
      for (const well of wells) {
        assert.ok(well.level >= 0 && well.level <= 1.4, name)
        assert.ok(well.rim >= 0 && well.rim <= 1, name)
        assert.ok(['fill', 'soft', 'deep', 'signal'].includes(well.ink), name)
      }
    }
  }
})

test('pictures stay clear of the text beside or above them', () => {
  for (const [place, cols, rows, clear] of screens) {
    for (const [name, picture] of Object.entries(pictures)) {
      if (place === 'corner' && name === 'drop') continue
      const liquid = name === 'drop'
      lines(picture(cols, rows, placeFor(place, cols, rows, clear, liquid)), cols).forEach((line, row) => line.forEach((well, col) => {
        const text = place === 'below' ? row < clear : col < Math.floor(cols * 0.45)
        if (text) assert.equal(well.level, 0, `${name} covers the text at ${cols}×${rows}`)
      }))
    }
  }
})

test('the sample label is a whole QR code, or bars where the code does not fit', () => {
  assert.equal(code.length, 21)
  assert.ok(code.every((line) => line.length === 21))
  const drawn = (cols, rows, clear) => lines(label(cols, rows, placeFor('below', cols, rows, clear)), cols)
    .map((line) => line.map((well) => (well.level ? '#' : '.')).join('')).filter((line) => line.includes('#'))

  assert.deepEqual(drawn(26, 52, 21).map((line) => line.slice(3, 24)), code.map((line) => line))
  const large = drawn(55, 74, 14)
  assert.equal(large.length, 42)
  assert.equal(large[0], large[1])
  const short = drawn(25, 40, 19)
  assert.ok(short.length >= 6)
  assert.equal(new Set(short).size, 1)
})

test('an error page draws every digit of its number', () => {
  const [cols, rows] = [26, 30]
  const drawn = lines(digits(419)(cols, rows, placeFor('below', cols, rows)), cols)
    .map((line) => line.map((well) => (well.level ? '#' : ' ')).join('')).filter((line) => line.trim())
  assert.deepEqual(drawn.filter((_, row) => row % 2 === 0).map((line) => line.slice(2).replace(/(.)\1/g, '$1').trimEnd()), [
    '# #  #  ###', '# # ##  # #', '###  #  ###', '  #  #    #', '  # ### ###',
  ])
})

test('replicates of a sample match and each dilution is weaker than the one before', () => {
  const [cols, rows] = [54, 31]
  const area = placeFor('side', cols, rows)
  const levels = lines(dilution(cols, rows, area), cols).map((line) => line.slice(area.x).map((well) => well.level))
  const filled = levels.flatMap((line, row) => (line[0] ? [row] : []))
  assert.equal(filled.length % 3, 0)
  assert.ok(filled.length >= 15)
  for (let sample = 0; sample < filled.length; sample += 3) {
    assert.deepEqual(levels[filled[sample]], levels[filled[sample + 1]])
    assert.deepEqual(levels[filled[sample]], levels[filled[sample + 2]])
    levels[filled[sample]].reduce((before, level) => {
      assert.ok(level <= before)
      return level
    })
  }
})

test('the control chart signals its single result outside the limits', () => {
  for (const [place, cols, rows, clear] of screens.filter(([place]) => place !== 'corner')) {
    const area = placeFor(place, cols, rows, clear)
    if (area.h < 9) continue
    const signals = lines(control(cols, rows, area), cols)
      .flatMap((line, row) => line.flatMap((well, col) => (well.ink === 'signal' ? [{ row, col, level: well.level }] : [])))
    assert.equal(new Set(signals.map((well) => well.col)).size, 1)
    assert.equal(signals.filter((well) => well.level > 1).length, 1)
  }
})

test('the drop hangs above the liquid and inside the plate', () => {
  for (const [place, cols, rows, clear] of screens.filter(([place]) => place !== 'corner')) {
    const area = placeFor(place, cols, rows, clear, true)
    const { cy, radius, tip } = dropShape(cols, rows, area)
    assert.ok(cy + radius <= rows - liquidRows)
    if (radius >= 1.8) assert.ok(tip > area.y - 0.001)
  }
})
