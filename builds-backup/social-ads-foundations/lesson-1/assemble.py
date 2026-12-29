import json,subprocess,re
base='/home/hatch/workspace/social-ads-foundations/lesson-1'
scenes=json.load(open(base+'/scenes.json'))
def dur(p): return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',p]))
def ts(s):
 h=int(s//3600);m=int(s%3600//60);sec=s%60;return f'{h:02d}:{m:02d}:{sec:06.3f}'.replace('.',',')
# captions + script
t=0; cues=[]; script=['# Lesson 1.1 The Attention Economy — Script\n']
for i,sc in enumerate(scenes,1):
 d=dur(f'{base}/audio/scene-{i:02d}.mp3')+0.6
 script.append(f"\n## {i}. {sc['title']}\n\n{sc['narration']}\n")
 sents=re.split(r'(?<=[.!?]) ',sc['narration']); total=sum(len(x) for x in sents); ct=t
 for s in sents:
  cd=d*len(s)/total; cues.append((ct,ct+cd-0.05,s)); ct+=cd
 t+=d
open(base+'/script-lesson-1-1.md','w').write(''.join(script))
open(base+'/captions-lesson-1-1.srt','w').write('\n'.join(f'{i}\n{ts(a)} --> {ts(b)}\n{s}\n' for i,(a,b,s) in enumerate(cues,1)))
# scene videos with slow zoom
for i,sc in enumerate(scenes,1):
 d=dur(f'{base}/audio/scene-{i:02d}.mp3')+0.6; frames=int(d*30)
 subprocess.run(['ffmpeg','-y','-v','error','-loop','1','-i',f'{base}/scenes/scene-{i:02d}.png','-i',f'{base}/audio/scene-{i:02d}.mp3','-vf',f"scale=1920:1080,zoompan=z='min(1+0.00035*on,1.035)':d={frames}:s=1920x1080:fps=30,format=yuv420p",'-af','apad=pad_dur=0.6','-t',str(d),'-c:v','libx264','-preset','medium','-crf','20','-c:a','aac','-b:a','160k',f'{base}/scenes/scene-{i:02d}.mp4'],check=True)
open(base+'/concat.txt','w').write('\n'.join(f"file '{base}/scenes/scene-{i:02d}.mp4'" for i in range(1,13)))
subprocess.run(['ffmpeg','-y','-v','error','-f','concat','-safe','0','-i',base+'/concat.txt','-vf',f"subtitles={base}/captions-lesson-1-1.srt:force_style='FontName=DejaVu Sans,FontSize=22,Bold=1,PrimaryColour=&HFFFFFF,OutlineColour=&H80000000,BorderStyle=3,BackColour=&HA0000000,Alignment=2,MarginV=36'",'-c:v','libx264','-preset','medium','-crf','20','-c:a','copy',base+'/lesson-1-1-attention-economy.mp4'],check=True)
print('duration',t)
