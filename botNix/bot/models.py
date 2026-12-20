from django.db import models

import os

from langchain.text_splitter import CharacterTextSplitter
from langchain.document_loaders import TextLoader
from langchain.embeddings import HuggingFaceEmbeddings
from django.conf import settings

from langchain.vectorstores import Pinecone
import pinecone

from langchain.llms import HuggingFaceHub

from langchain import PromptTemplate

from langchain.schema.runnable import RunnablePassthrough
from langchain.schema.output_parser import StrOutputParser


"""
https://medium.com/credera-engineering/build-a-simple-rag-chatbot-with-langchain-b96b233e1b2a
"""



class ChatBot():
	loader = TextLoader(os.path.join(settings.BASE_DIR, 'static', 'phoenix.txt'))
	documents = loader.load()
	text_splitter = CharacterTextSplitter(chunk_size=1000, chunk_overlap=4)
	docs = text_splitter.split_documents(documents)
	embeddings = HuggingFaceEmbeddings()


	# Initialize Pinecone client
	pinecone.init(
	    api_key= settings.PINECONE_API_KEY,
	    environment='gcp-starter'
	)

	# Define Index Name
	index_name = "langchain-demo"

	# Checking Index
	if index_name not in pinecone.list_indexes():
	# Create new Index
		pinecone.create_index(name=index_name, metric="cosine", dimension=768)
		docsearch = Pinecone.from_documents(docs, embeddings, index_name=index_name)
	else:
	# Link to the existing index
		docsearch = Pinecone.from_existing_index(index_name, embeddings)


	repo_id = "mistralai/Mixtral-8x7B-Instruct-v0.1"
	llm = HuggingFaceHub(
	  repo_id=repo_id, 
	  model_kwargs={"temperature": 0.8, "top_k": 50}, 
	  huggingfacehub_api_token=settings.HUNGING_FACE_API_KEY
	)

	#template = """
	#Vous êtes un assistant virtuel pour une boutique de lunettes en ligne. Les clients vous poseront des questions sur nos produits. Utilisez le contexte suivant pour répondre à la question. Si vous ne connaissez pas la réponse, dites simplement que vous ne savez pas. Gardez la réponse concise, en utilisant au maximum 2 phrases.
	#Contexte: {contexte}
	#Question: {question}
	#Réponse: 
	#"""

	template = """
	Réponse: 
	"""

	prompt = PromptTemplate(
	  template=template, 
	  input_variables=["contexte", "question"]
	)


	rag_chain = (
	  {"contexte": docsearch.as_retriever(),  "question": RunnablePassthrough()} 
	  | prompt 
	  | llm
	  | StrOutputParser() 
	)



	class Meta:
		# Spécifie que ce modèle ne doit pas être géré en base de données
		managed = False

