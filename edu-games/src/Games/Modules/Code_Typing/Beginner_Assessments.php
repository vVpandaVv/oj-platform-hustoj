<?php
declare(strict_types=1);
namespace EduGames\Games\Modules\Code_Typing;

final class Beginner_Assessments {
    public static function samples(): array {
        $programs=[
            ['python','shopping','장보기 계산',<<<'CODE'
budget = input("Budget: ")
budget = int(budget)
prices = [1200, 800, 1500, 600, 900]
total = 0
count = 0
for price in prices:
    total = total + price
    count = count + 1
print("Items:", count)
print("Total:", total)
if total > budget:
    extra = total - budget
    print("Need:", extra)
else:
    change = budget - total
    print("Change:", change)
discount = 0
if total >= 5000:
    discount = 500
payment = total - discount
print("Discount:", discount)
print("Payment:", payment)
CODE],
            ['python','scores','학급 점수 집계',<<<'CODE'
name = input("Class: ")
scores = [72, 85, 64, 91, 78, 88]
total = 0
passed = 0
highest = 0
for score in scores:
    total = total + score
    if score >= 80:
        passed = passed + 1
    if score > highest:
        highest = score
count = len(scores)
average = total / count
print("Class:", name)
print("Students:", count)
print("Average:", average)
print("Passed:", passed)
print("Highest:", highest)
if average >= 80:
    print("Goal reached")
else:
    print("Keep learning")
CODE],
            ['python','walking','일주일 걷기 기록',<<<'CODE'
goal = input("Daily goal: ")
goal = int(goal)
steps = [4200, 6100, 5300, 7800, 4900, 8200, 6500]
total = 0
success = 0
day = 1
for value in steps:
    print("Day", day, value)
    total = total + value
    if value >= goal:
        success = success + 1
    day = day + 1
average = total / 7
print("Total:", total)
print("Average:", average)
print("Successful days:", success)
remaining = 7 - success
print("Other days:", remaining)
if success >= 5:
    print("Weekly goal reached")
else:
    print("Try again next week")
CODE],
            ['python','bus','버스 승객 기록',<<<'CODE'
capacity = input("Seats: ")
capacity = int(capacity)
arrivals = [5, 8, 3, 6, 4]
passengers = 0
stop = 1
for people in arrivals:
    passengers = passengers + people
    print("Stop:", stop)
    print("Passengers:", passengers)
    if passengers > capacity:
        standing = passengers - capacity
        print("Standing:", standing)
    else:
        empty = capacity - passengers
        print("Empty seats:", empty)
    stop = stop + 1
fare = 1200
income = passengers * fare
print("Final passengers:", passengers)
print("Fare:", fare)
print("Income:", income)
CODE],
        ];
        foreach([
            ['scores','점수와 통과 인원','int values[6] = {72, 85, 64, 91, 78, 88};',6,80],
            ['walking','걷기 목표 집계','int values[7] = {4200, 6100, 5300, 7800, 4900, 8200, 6500};',7,6000],
            ['stock','매장 재고 집계','int values[5] = {12, 8, 15, 6, 9};',5,10],
            ['temperature','기온 관측 집계','int values[7] = {21, 24, 27, 23, 29, 26, 22};',7,25],
        ] as [$id,$title,$list,$count,$goal]){
            $content=implode("\n",[
                '#include <stdio.h>','', 'int main(void) {','    '.$list,'    int goal = '.$goal.';','    int total = 0;','    int passed = 0;','    int highest = 0;','    int i;','',
                '    printf("Goal: ");','    scanf("%d", &goal);','    for (i = 0; i < '.$count.'; i++) {','        total = total + values[i];','        if (values[i] >= goal) {','            passed = passed + 1;','        }','        if (values[i] > highest) {','            highest = values[i];','        }','    }','',
                '    printf("Total: %d\n", total);','    printf("Passed: %d\n", passed);','    printf("Highest: %d\n", highest);','    if (passed >= 3) {','        printf("Goal reached\n");','    } else {','        printf("Try again\n");','    }','    return 0;','}',
            ]);
            $programs[]=['c',$id,$title,$content];
        }
        return array_map(static fn($p)=>['id'=>($p[0]==='python'?'py':'c').'-beginner-'.$p[1],'language'=>$p[0],'mode'=>'assessment','difficulty'=>'beginner','title'=>'초급 · '.$p[2],'description'=>'입출력·변수·리스트(배열)·연산·선택·반복','content'=>$p[3],'inputPolicy'=>'표준 입력 사용 · 코드는 실행하지 않고 직접 타이핑합니다.'],$programs);
    }
}
