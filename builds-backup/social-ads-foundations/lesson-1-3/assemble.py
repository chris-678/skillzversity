import json,subprocess,re
base='/home/hatch/workspace/social-ads-foundations/lesson-1-3'
scenes=json.load(open(base+'/scenes.json'))
def dur(p): return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',p]))
total=dur(base+'/audio/narration-full.mp3')
words=[len(s['narration'].split()) for s in scenes]; W=sum(words)
durs=[total*w/W for w in words]
def ts(s):
 h=int(s//3600);m=int(s%3600//60);sec=s%60;return f'{h:02d}:{m:02d}:{sec:06.3f}'.replace('.',',')
t=0;cues=[];script=['# Lesson 1.3 Objectives and the Funnel — Script\n\nVoice: one continuous narration pass, the supervising assistant reference voice, steady pace. No Ads Manager interface is shown in this lesson, so no interface recreation is used; objectives are taught with branded diagrams. Literal demo capture remains required for any future interface scene.\n']
for i,sc in enumerate(scenes):
 d=durs[i]
 script.append(f"\n## {i+1}. {sc['title']}\n\n{sc['narration']}\n")
 sents=re.split(r'(?<=[.!?]) ',sc['narration']); tot=sum(len(x) for x in sents); ct=t
 for s in sents:
  cd=d*len(s)/tot; cues.append((ct,ct+cd-0.05,s)); ct+=cd
 t+=d
open(base+'/script-lesson-1-3.md','w').write(''.join(script))
open(base+'/captions-lesson-1-3.srt','w').write('\n'.join(f'{i}\n{ts(a)} --> {ts(b)}\n{s}\n' for i,(a,b,s) in enumerate(cues,1)))
# video track: scenes with cursor travel, silent; then mux single continuous narration
for i,sc in enumerate(scenes,1):
 d=durs[i-1]; x2,y2=sc['target']; x1,y1=max(60,x2-420),min(900,y2+220)
 fx=f"if(lt(t,3),{x1}+({x2-x1})*t/3,{x2})"; fy=f"if(lt(t,3),{y1}+({y2-y1})*t/3,{y2})"
 fc=f"[0:v]fps=30,format=yuv420p[bg];[bg][1:v]overlay=x='{fx}':y='{fy}'[v]"
 subprocess.run(['ffmpeg','-y','-v','error','-loop','1','-i',f'{base}/scenes/scene-{i:02d}.png','-loop','1','-i',base+'/cursor.png','-filter_complex',fc,'-map','[v]','-t',str(d),'-c:v','libx264','-preset','veryfast','-crf','20',f'{base}/scenes/scene-{i:02d}.mp4'],check=True)
 print('scene',i,round(d,1))
open(base+'/concat.txt','w').write('\n'.join(f"file '{base}/scenes/scene-{i:02d}.mp4'" for i in range(1,13)))
subprocess.run(['ffmpeg','-y','-v','error','-f','concat','-safe','0','-i',base+'/concat.txt','-c','copy',base+'/video-silent.mp4'],check=True)
# smaller captions FontSize 12 (Lesson 1.1 was 22; sample shown was 10) in bottom safe strip, mux continuous narration
subprocess.run(['ffmpeg','-y','-v','error','-i',base+'/video-silent.mp4','-i',base+'/audio/narration-full.mp3','-vf',f"subtitles={base}/captions-lesson-1-3.srt:force_style='FontName=DejaVu Sans,FontSize=12,Bold=1,PrimaryColour=&HFFFFFF,OutlineColour=&H80000000,BorderStyle=3,BackColour=&H90000000,Alignment=2,MarginV=42'",'-map','0:v','-map','1:a','-c:v','libx264','-preset','veryfast','-crf','20','-c:a','aac','-b:a','160k','-shortest',base+'/lesson-1-3-objectives-and-the-funnel.mp4'],check=True)
print('duration',total,'wpm',round(W/(total/60)))
