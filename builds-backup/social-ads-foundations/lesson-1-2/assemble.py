import json,subprocess,re
base='/home/hatch/workspace/social-ads-foundations/lesson-1-2'
scenes=json.load(open(base+'/scenes.json'))
def dur(p): return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',p]))
def ts(s):
 h=int(s//3600);m=int(s%3600//60);sec=s%60;return f'{h:02d}:{m:02d}:{sec:06.3f}'.replace('.',',')
t=0;cues=[];script=['# Lesson 1.2 Campaigns, Ad Sets & Ads — Script\n']
for i,sc in enumerate(scenes,1):
 d=dur(f'{base}/audio/scene-{i:02d}.mp3')+0.6
 script.append(f"\n## {i}. {sc.get('title') or sc.get('label')}\n\n{sc['narration']}\n")
 sents=re.split(r'(?<=[.!?]) ',sc['narration']);total=sum(len(x) for x in sents);ct=t
 for s in sents:
  cd=d*len(s)/total;cues.append((ct,ct+cd-0.05,s));ct+=cd
 t+=d
open(base+'/script-lesson-1-2.md','w').write(''.join(script))
open(base+'/captions-lesson-1-2.srt','w').write('\n'.join(f'{i}\n{ts(a)} --> {ts(b)}\n{s}\n' for i,(a,b,s) in enumerate(cues,1)))
for i,sc in enumerate(scenes,1):
 d=dur(f'{base}/audio/scene-{i:02d}.mp3')+0.6
 if 'target' in sc:
  x2,y2=sc['target'];x1,y1=x2-420,y2+260
  # cursor travels in first 3s then rests on target
  fx=f"if(lt(t,3),{x1}+({x2-x1})*t/3,{x2})"; fy=f"if(lt(t,3),{y1}+({y2-y1})*t/3,{y2})"
  fc=f"[0:v]fps=30,format=yuv420p[bg];[bg][2:v]overlay=x='{fx}':y='{fy}'[v]"
  cmd=['ffmpeg','-y','-v','error','-loop','1','-i',f'{base}/scenes/scene-{i:02d}.png','-i',f'{base}/audio/scene-{i:02d}.mp3','-loop','1','-i',base+'/cursor.png','-filter_complex',fc,'-map','[v]','-map','1:a','-af','apad=pad_dur=0.6','-t',str(d),'-c:v','libx264','-preset','veryfast','-crf','20','-c:a','aac','-b:a','160k',f'{base}/scenes/scene-{i:02d}.mp4']
 else:
  frames=int(d*30)
  cmd=['ffmpeg','-y','-v','error','-loop','1','-i',f'{base}/scenes/scene-{i:02d}.png','-i',f'{base}/audio/scene-{i:02d}.mp3','-vf',f"scale=1920:1080,zoompan=z='min(1+0.0003*on,1.03)':d={frames}:s=1920x1080:fps=30,format=yuv420p",'-af','apad=pad_dur=0.6','-t',str(d),'-c:v','libx264','-preset','veryfast','-crf','20','-c:a','aac','-b:a','160k',f'{base}/scenes/scene-{i:02d}.mp4']
 subprocess.run(cmd,check=True);print('scene',i,round(d,1))
open(base+'/concat.txt','w').write('\n'.join(f"file '{base}/scenes/scene-{i:02d}.mp4'" for i in range(1,13)))
# smaller captions: FontSize 15 (Lesson 1.1 used 22), sitting in bottom safe strip
subprocess.run(['ffmpeg','-y','-v','error','-f','concat','-safe','0','-i',base+'/concat.txt','-vf',f"subtitles={base}/captions-lesson-1-2.srt:force_style='FontName=DejaVu Sans,FontSize=15,Bold=1,PrimaryColour=&HFFFFFF,OutlineColour=&H80000000,BorderStyle=3,BackColour=&H90000000,Alignment=2,MarginV=42'",'-c:v','libx264','-preset','veryfast','-crf','20','-c:a','copy',base+'/lesson-1-2-campaigns-ad-sets-ads.mp4'],check=True)
print('duration',t)
