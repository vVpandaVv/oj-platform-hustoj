( () => {
	'use strict';
	const initials = [ ...'ㄱㄲㄴㄷㄸㄹㅁㅂㅃㅅㅆㅇㅈㅉㅊㅋㅌㅍㅎ' ];
	const vowels = [ ...'ㅏㅐㅑㅒㅓㅔㅕㅖㅗㅘㅙㅚㅛㅜㅝㅞㅟㅠㅡㅢㅣ' ];
	const finals = [
		'',
		...'ㄱㄲㄳㄴㄵㄶㄷㄹㄺㄻㄼㄽㄾㄿㅀㅁㅂㅄㅅㅆㅇㅈㅊㅋㅌㅍㅎ',
	];
	const compounds = {
		ㄳ: 'ㄱㅅ',
		ㄵ: 'ㄴㅈ',
		ㄶ: 'ㄴㅎ',
		ㄺ: 'ㄹㄱ',
		ㄻ: 'ㄹㅁ',
		ㄼ: 'ㄹㅂ',
		ㄽ: 'ㄹㅅ',
		ㄾ: 'ㄹㅌ',
		ㄿ: 'ㄹㅍ',
		ㅀ: 'ㄹㅎ',
		ㅄ: 'ㅂㅅ',
		ㅘ: 'ㅗㅏ',
		ㅙ: 'ㅗㅐ',
		ㅚ: 'ㅗㅣ',
		ㅝ: 'ㅜㅓ',
		ㅞ: 'ㅜㅔ',
		ㅟ: 'ㅜㅣ',
		ㅢ: 'ㅡㅣ',
	};
	const keys = Object.fromEntries(
		[ ...'ㅂㅈㄷㄱㅅㅛㅕㅑㅐㅔㅁㄴㅇㄹㅎㅗㅓㅏㅣㅋㅌㅊㅍㅠㅜㅡ' ].map(
			( ch, i ) => [
				ch,
				{ key: 'QWERTYUIOPASDFGHJKLZXCVBNM'[ i ], shift: false },
			]
		)
	);
	for ( const [ ch, key ] of Object.entries( {
		ㅃ: 'Q',
		ㅉ: 'W',
		ㄸ: 'E',
		ㄲ: 'R',
		ㅆ: 'T',
		ㅒ: 'O',
		ㅖ: 'P',
	} ) ) {
		keys[ ch ] = { key, shift: true };
	}
	const punctuation = {
		'.': [ '.', false ],
		',': [ ',', false ],
		'?': [ '/', true ],
		'!': [ '1', true ],
		':': [ ';', true ],
		';': [ ';', false ],
		"'": [ "'", false ],
		'"': [ "'", true ],
		'-': [ '-', false ],
		'(': [ '9', true ],
		')': [ '0', true ],
	};
	const columns = [
		'1QAZ',
		'2WSX',
		'3EDC',
		'4RFV',
		'5TGB',
		'6YHN',
		'7UJM',
		'8IK,',
		'9OL.',
		"0P/;'-",
		' ',
	];
	const laneOf = ( key ) =>
		columns.findIndex( ( col ) => col.includes( key ) );
	function tokenize( text ) {
		const tokens = [];
		for ( const [ charIndex, ch ] of [
			...text.normalize( 'NFC' ),
		].entries() ) {
			const syllable = ch.codePointAt( 0 ) - 0xac00;
			const parts =
				syllable >= 0 && syllable < 11172
					? [
							initials[ Math.floor( syllable / 588 ) ],
							vowels[ Math.floor( syllable / 28 ) % 21 ],
							finals[ syllable % 28 ],
						].join( '' )
					: ch;
			for ( const part of parts ) {
				for ( const glyph of compounds[ part ] || part ) {
					let input = keys[ glyph ];
					if ( ! input && /^[a-z0-9]$/i.test( glyph ) ) {
						input = { key: glyph.toUpperCase(), shift: false };
					}
					if ( ! input && /\s/u.test( glyph ) ) {
						input = { key: ' ', shift: false };
					}
					if ( ! input && punctuation[ glyph ] ) {
						input = {
							key: punctuation[ glyph ][ 0 ],
							shift: punctuation[ glyph ][ 1 ],
						};
					}
					if ( ! input ) {
						throw Error( '입력할 수 없는 문자: ' + glyph );
					}
					tokens.push( {
						...input,
						glyph: /\s/u.test( glyph ) ? '␣' : glyph,
						charIndex,
						lane: laneOf( input.key ),
					} );
				}
			}
		}
		return tokens;
	}
	const passages = {
		ko: {
			words: [
				[ '시작하는 단어', '한글 사과 학교 바다 친구 하늘 음악 나무' ],
				[ '자연 산책', '구름 바람 햇빛 강물 별빛 노을 숲길 풀꽃' ],
				[
					'학교 생활',
					'교실 책상 공부 연필 수업 운동장 도서관 선생님',
				],
				[ '음식 시간', '김밥 떡볶이 수박 딸기 우유 국수 당근 빵집' ],
				[
					'동물 친구',
					'고양이 강아지 토끼 사슴 호랑이 참새 나비 펭귄',
				],
				[
					'모음과 받침',
					'과일 의자 외투 귀걸이 돼지 닭볶음 읽기 넓이',
				],
				[ '쌍자음 도전', '까치 꼬마 딸기 뿌리 쓰기 씨앗 짝꿍 깨끗이' ],
				[
					'리듬 있는 말',
					'하하 또또 톡톡 똑똑 씩씩 꾹꾹 반짝반짝 알록달록',
				],
			],
			short: [
				[ '한 걸음', '한 걸음 더 가면 새로운 길이 보여.' ],
				[ '비 오는 날', '창문 밖에 비가 와. 우산을 함께 쓰자.' ],
				[ '책 속 여행', '책을 펼치면 새로운 세상이 열린다.' ],
				[ '친구의 응원', '틀려도 괜찮아. 다시 하면 더 잘할 수 있어!' ],
				[ '운동장', '친구들과 공을 차며 신나게 뛰었다.' ],
				[ '나의 속도', '조금 느려도 좋아. 내 박자를 찾아가자.' ],
				[ '초록 숲', '초록 잎 사이로 햇빛이 반짝인다.' ],
				[ '오늘의 목표', '작은 목표 하나를 정하고 끝까지 해 보자.' ],
			],
			long: [
				[
					'아침의 시작',
					'아침에 창문을 열었다. 시원한 바람이 방 안으로 들어왔다. 오늘은 새로운 일을 해 보고 싶다. 가방을 챙기고 친구를 만나러 학교로 향했다.',
				],
				[
					'작은 연습',
					'처음에는 손가락이 자꾸 엉켰다. 서두르지 않고 한 글자씩 박자를 따라 눌렀다. 어제보다 조금 나아진 내가 보였다. 작은 연습이 모여 큰 변화를 만든다.',
				],
				[
					'도서관의 지도',
					'도서관에서 지도를 발견했다. 지도에는 마을의 골목과 공원이 그려져 있었다. 친구와 함께 표시된 길을 걸었다. 익숙한 동네가 새롭게 보였다.',
				],
				[
					'함께 만드는 하루',
					'우리는 교실 뒤에 작은 화분을 놓았다. 물을 주는 순서를 정하고 매일 잎을 살폈다. 어느 날 새싹 옆에 작은 꽃이 피었다. 모두가 함께 웃었다.',
				],
			],
		},
		en: {
			words: [
				[
					'First words',
					'apple book music school friend happy green water',
				],
				[
					'Outside',
					'cloud river forest flower summer spring ocean rainbow',
				],
				[
					'At school',
					'pencil lesson teacher window library paper desk study',
				],
				[
					'Food time',
					'banana carrot bread cheese coffee cookie pizza dinner',
				],
				[
					'Animals',
					'rabbit kitten puppy horse panda butterfly tiger penguin',
				],
				[
					'Everyday',
					'morning evening travel family garden picture smile dream',
				],
				[
					'Double letters',
					'apple balloon letter yellow little happy coffee summer',
				],
				[
					'Longer words',
					'adventure beautiful chocolate different together wonderful keyboard practice',
				],
			],
			short: [
				[ 'One more step', 'Take one more step and find a new path.' ],
				[
					'Rainy day',
					'The rain is falling. We can share an umbrella.',
				],
				[ 'Keep trying', 'A mistake is a chance to try again!' ],
				[ 'At the library', 'Open a book and discover a new world.' ],
				[
					'Your own beat',
					'Find your rhythm and keep moving forward.',
				],
				[
					'The garden',
					'A small green leaf is growing in our garden.',
				],
				[
					'Good friends',
					'A good friend listens and helps you smile.',
				],
				[ "Today's goal", 'Choose one small goal and do your best.' ],
			],
			long: [
				[
					'A fresh start',
					'I opened the window in the morning. A cool breeze came into my room. Today is a chance to learn something new. I packed my bag and walked to school with a smile.',
				],
				[
					'Little by little',
					'My fingers felt slow at first. I stopped rushing and followed the beat one letter at a time. Every small practice made a difference. Now I can see how far I have come.',
				],
				[
					'The old map',
					'We found an old map in the library. It showed a quiet park and a hidden path. My friend and I followed the lines. Our familiar town became a place full of surprises.',
				],
				[
					'Our small garden',
					'We put a small plant near the classroom window. Each day we took turns watering it. One morning a tiny flower opened. We were proud of what we had made together.',
				],
			],
		},
	};
	const extraWords = {
		ko: [
			'가방 신발 시계 사진 이름 마음 오늘 내일 아침 저녁 가족 마을 소리 웃음 이야기 생각 약속 선물 노래 기분 소풍 놀이 길 연습',
			'산 들판 호수 파도 계곡 돌멩이 모래 언덕 새벽 이슬 번개 무지개 안개 눈송이 빗방울 단풍 낙엽 뿌리 줄기 가지 꽃잎 새싹 나뭇잎 지평선',
			'칠판 지우개 공책 교과서 필통 가위 풀 자 교문 복도 급식실 체육관 과학실 방송실 미술실 알림장 시간표 발표 질문 실험 체육 모둠 방학 졸업',
			'감자 고구마 오이 호박 토마토 복숭아 포도 귤 참외 멜론 배 사탕 요구르트 주스 보리차 달걀 치즈 만두 주먹밥 비빔밥 샐러드 수프 식빵 초콜릿',
			'기린 코끼리 다람쥐 여우 곰 수달 얼룩말 코알라 돌고래 고래 물개 거북이 악어 개구리 두루미 독수리 부엉이 오리 갈매기 금붕어 잠자리 무당벌레 꿀벌 달팽이',
			'과자 사과즙 왕관 광장 괴물 회의 세계 계단 가위 기차 전기 가을 겨울 연꽃 젊음 앉기 삶 몫 흙 값 여덟 괜찮다 넓다 읽다',
			'딱지 뚜껑 떡국 땅콩 뿔 뽀뽀 빨래 뺄셈 뻐꾸기 쌀 쌍둥이 썰매 쑥 숫자 쓰레기 싸움 어깨 토끼 새끼 껍질 꼬리 꾸러미 깨달음 찌개',
			'두근두근 살금살금 빙글빙글 둥실둥실 보슬보슬 소곤소곤 재잘재잘 폴짝폴짝 콩닥콩닥 사각사각 또박또박 주렁주렁 출렁출렁 울긋불긋 오순도순 도란도란 차근차근 흔들흔들 반듯반듯 쌩쌩 쑥쑥 찰칵 보글보글 퐁당',
		],
		en: [
			'bag shoes clock photo name heart today tomorrow night day home room road light sound laugh story idea gift song color game play learn',
			'mountain lake wave valley stone sand hill dawn dew thunder mist snow rain autumn leaf root stem branch seed planet moon star sunshine breeze',
			'eraser notebook textbook scissors ruler gate hall lunch gym science art board timetable question answer test team holiday class chair project club break uniform',
			'potato tomato peach grape orange lemon melon pear candy yogurt juice tea egg milk rice noodle salad soup sandwich honey breakfast lunch snack cake',
			'giraffe elephant squirrel fox bear otter zebra koala dolphin whale seal turtle frog eagle owl duck seagull goldfish dragonfly ladybug bee snail deer monkey',
			'afternoon weekend journey cousin sister brother parent uncle aunt neighbor city village street bridge ticket map market store kitchen bedroom bathroom picnic hobby promise',
			'bottle rabbit ladder dinner butter cherry bubble jelly cotton umbrella mirror soccer tennis wallet tunnel pepper broccoli cabbage goose spoon wheel grass strawberry common',
			'imagination information celebration environment discovery friendship confidence curiosity experience challenge communication education adventure solution observation creativity cooperation achievement responsibility experiment imagination technology attention concentration',
		],
	};
	const extraTopics = {
		ko: [
			[
				'운동과 놀이',
				'축구 농구 야구 배구 탁구 수영 달리기 줄넘기 피구 배드민턴 볼링 양궁 골대 공 배트 라켓 그물 운동화 유니폼 응원 경기 심판 작전 결승',
			],
			[
				'과학과 우주',
				'태양 지구 달 화성 목성 토성 은하 우주 별자리 로켓 위성 망원경 중력 빛 온도 속도 물질 자석 전구 전선 전류 에너지 관찰 탐구',
			],
			[
				'여행과 도시',
				'기차 버스 지하철 자전거 비행기 배 공항 역 정류장 터널 다리 횡단보도 신호등 지도 여행 표 여권 숙소 박물관 미술관 궁궐 시장 항구 광장',
			],
			[
				'예술과 취미',
				'그림 색연필 물감 붓 도화지 조각 종이접기 공예 만화 영화 연극 무대 춤 안무 리듬 박자 피아노 기타 바이올린 드럼 합창 악보 작곡 전시',
			],
		],
		en: [
			[
				'Sports and play',
				'football basketball baseball volleyball pingpong swimming running jump badminton bowling archery goal ball bat racket net sneakers cheer match referee strategy final medal winner',
			],
			[
				'Science and space',
				'sun earth mars jupiter saturn galaxy universe constellation rocket satellite telescope gravity temperature speed matter magnet bulb wire current energy observe explore atom orbit',
			],
			[
				'Travel and town',
				'train bus subway bicycle airplane boat airport station stop traffic crosswalk signal passport hotel museum gallery palace harbor square fountain tower beach island suitcase',
			],
			[
				'Art and hobbies',
				'drawing crayon paint brush sketch sculpture origami craft comic movie drama stage dance rhythm beat piano guitar violin drum choir score melody compose exhibition',
			],
		],
	};
	for ( const language of [ 'ko', 'en' ] ) {
		passages[ language ].words.forEach( ( sample, i ) => {
			sample[ 1 ] += ' ' + extraWords[ language ][ i ];
		} );
		passages[ language ].words.push( ...extraTopics[ language ] );
	}
	function shuffleWords( text, random = Math.random, recent = [] ) {
		const words = [ ...new Set( text.trim().split( /\s+/u ) ) ];
		for ( let i = words.length - 1; i > 0; i-- ) {
			const j = Math.floor( random() * ( i + 1 ) );
			[ words[ i ], words[ j ] ] = [ words[ j ], words[ i ] ];
		}
		const seen = new Set( recent.slice( -Math.floor( words.length / 3 ) ) );
		return words
			.filter( ( word ) => ! seen.has( word ) )
			.concat( words.filter( ( word ) => seen.has( word ) ) )
			.join( ' ' );
	}
	function samples( language, mode ) {
		const list = ( passages[ language ]?.[ mode ] || [] ).map(
			( [ title, text ], i ) => ( {
				id: language + '-' + mode + '-' + i,
				title,
				text,
			} )
		);
		if ( mode === 'words' && list.length ) {
			const all = [
				...new Set(
					list.flatMap( ( item ) => item.text.split( /\s+/u ) )
				),
			];
			list.push( {
				id: language + '-words-all',
				title:
					( language === 'ko' ? '골고루 연습' : 'All words' ) +
					' · ' +
					all.length,
				text: all.join( ' ' ),
			} );
		}
		return list;
	}
	function chart(
		track,
		level,
		unit,
		text,
		pattern = 'mixed',
		repeat = true
	) {
		const words = text.trim().split( /\s+/u );
		const groups = words.map( ( word, i ) => ( {
			word,
			tokens: tokenize(
				word + ( repeat || i < words.length - 1 ? ' ' : '' )
			),
		} ) );
		const gap = { easy: 430, normal: 220, expert: 145 }[ level ];
		let raw;
		if ( ! track.chart ) {
			raw = track.points.map( ( p ) => p.ms );
		} else if ( level === 'easy' ) {
			raw = track.chart.beats;
		} else {
			raw = track.chart.levels[ level ].map( ( n ) => n[ 0 ] );
		}
		const slots = [];
		for ( const ms of [ ...new Set( raw ) ].sort( ( a, b ) => a - b ) ) {
			if (
				ms >= 900 &&
				ms < track.duration * 1000 - 600 &&
				( ! slots.length || ms - slots.at( -1 ) >= gap )
			) {
				slots.push( ms );
			}
		}
		const notes = [],
			phrases = [];
		let cursor = 0,
			source = 0;
		while ( cursor < slots.length && groups.length ) {
			const group = groups[ source % groups.length ];
			if ( cursor + group.tokens.length > slots.length ) {
				break;
			}
			const id = phrases.length;
			phrases.push( {
				word: group.word,
				start: notes.length,
				length: group.tokens.length,
			} );
			for ( const token of group.tokens ) {
				notes.push( {
					...token,
					token: true,
					group: id,
					section: 0,
					tick: slots[ cursor++ ] / unit,
					hold: 0,
					seed: notes.length,
				} );
			}
			source++;
			if ( ! repeat && source === groups.length ) {
				break;
			}
		}
		if ( ! notes.length || ( ! repeat && source < groups.length ) ) {
			throw Error(
				'이 글은 이 곡의 채보보다 깁니다. 기본·도전 채보나 더 긴 곡을 선택하세요.'
			);
		}
		if ( pattern !== 'tap' ) {
			for ( let i = 0; i < notes.length; i++ ) {
				const note = notes[ i ];
				if (
					note.key === ' ' ||
					i % ( pattern === 'layered' ? 3 : 4 ) !== 0
				) {
					continue;
				}
				const start = note.tick * unit;
				const active = notes
					.slice( Math.max( 0, i - 20 ), i )
					.filter(
						( n ) => ( n.tick + n.hold ) * unit > start
					).length;
				if ( active >= ( pattern === 'layered' ? 3 : 1 ) ) {
					continue;
				}
				const collision = notes
					.slice( i + 1 )
					.find(
						( n ) => n.lane === note.lane || n.key === note.key
					);
				const end = Math.min(
					start + ( pattern === 'layered' ? 1500 : 950 ),
					collision ? collision.tick * unit - 320 : Infinity,
					track.duration * 1000 - 400
				);
				if ( end - start >= 300 ) {
					note.hold = ( end - start ) / unit;
				}
			}
		}
		return {
			notes,
			phrases,
			sections: [ { row: 'text', at: -Infinity } ],
			duration: repeat
				? track.duration * 1000
				: Math.min(
						track.duration * 1000,
						Math.max(
							...notes.map( ( n ) => ( n.tick + n.hold ) * unit )
						) + 650
					),
		};
	}
	window.EduKeybeatText = {
		tokenize,
		samples,
		chart,
		columns,
		laneOf,
		shuffleWords,
	};
} )();
