// Wall-clock pacing is independent of all simulation clocks.
export function playbackTiming(speed=1){
    if(speed>=20)return {duration:250,dwell:250,interval:500};
    if(speed>=5)return {duration:800,dwell:1200,interval:2000};
    if(speed>=1)return {duration:1600,dwell:2400,interval:4000};
    return {duration:2400,dwell:3600,interval:6000};
}

export function playbackDelay(speed,elapsed=0,{animated=false}={}){
    const timing=playbackTiming(speed);
    return Math.max(animated?timing.dwell:0,timing.interval-Math.max(0,elapsed));
}
