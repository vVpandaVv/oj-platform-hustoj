import test from 'node:test';
import assert from 'node:assert/strict';
import {playbackTiming,playbackDelay} from '../resources/js/playback.js';

test('slow playback leaves time to watch a transfer and read its reason',()=>{
    for(const speed of [0.25,1,5,20]){
        const t=playbackTiming(speed);
        assert.equal(t.duration+t.dwell,t.interval);
        assert.equal(playbackDelay(speed,0),t.interval);
        assert.equal(playbackDelay(speed,t.duration,{animated:true}),t.dwell);
    }
    assert.equal(playbackTiming(0.25).interval,6000);
    assert.equal(playbackTiming(1).interval,4000);
    assert.ok(playbackTiming(1).duration>=1500);
});

test('multiple transfers retain reading time and overdue work never makes a negative timer',()=>{
    assert.equal(playbackDelay(1,3200,{animated:true}),2400);
    assert.equal(playbackDelay(1,9000),0);
    assert.equal(playbackDelay(0.25,12000,{animated:true}),3600);
});
