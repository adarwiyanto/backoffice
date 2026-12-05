const assert=require('node:assert/strict');
const f=require('../assets/js/numeric-id.js');
for(const [raw,display] of [['1000','1.000'],['2500000','2.500.000'],['1250.50','1.250,50'],['-250000','-250.000'],['0.5','0,5'],['7.25','7,25'],['','']]){
  assert.equal(f.format(raw),display);assert.equal(f.parse(display),raw);
}
assert.equal(f.pasteValue('2.500.000'),'2500000');
assert.equal(f.pasteValue('Rp 1.250,50'),'1250.50');
assert.equal(f.pasteValue('1250.50'),'1250.50');
assert.equal(f.pasteValue('1\t2'),null);
assert.equal(f.parse('abc'),null);
console.log('PASS numeric format/parse/paste');
